import { isIP } from "node:net";
import { and, eq, inArray } from "drizzle-orm";
import { z } from "zod";
import type { Config } from "../config.ts";
import type { Db } from "../db/client.ts";
import { messages, settings } from "../db/schema.ts";
import { recordOpen } from "../modules/public/tracking.ts";

type FeedConfig = Pick<Config, "TRACKING_PUBLIC_URL" | "TRACKING_SHARED_SECRET">;
const sequence = z.number().int().nonnegative();
const pageSize = 100;
const pageSchema = z.object({
  feed_id: z.string().regex(/^[a-f0-9]{32}$/).optional(),
  events: z.array(
    z.object({
      seq: sequence.positive(),
      id: z.guid(),
      ts: z.iso.datetime({ offset: true }).optional(),
      ip: z.string().max(64).optional(),
      ua: z.string().max(1024).optional()
    })
  ).max(pageSize)
});

// Older collectors have no feed identifier. Adopt their numeric cursor when that database is upgraded.
const cursorsSchema = z.union([sequence, z.object({
  active: z.string(),
  positions: z.record(z.string(), sequence)
})]);

/**
 * 按游标从公网打开追踪端点拉取 1×1 像素打开事件并写入本地追踪统计。
 * 复用 `recordOpen()` 单一写入路径，保证机器打开识别与软退计数清零口径一致。
 */
export async function syncTrackingEvents(db: Db, config: FeedConfig, fetchEvents: typeof fetch = fetch) {
  const { TRACKING_PUBLIC_URL: endpoint, TRACKING_SHARED_SECRET: secret } = config;
  if (!endpoint && !secret) return;
  if (!endpoint || !secret) throw new Error("公网打开追踪同步配置不完整");
  const url = new URL(endpoint);
  const key = `tracking_cursor:${url.href}`;
  const [stored] = await db.select().from(settings).where(eq(settings.key, key));
  const initial = cursorsSchema.parse(stored?.value ?? 0);
  let after = typeof initial === "number" ? initial : initial.positions[initial.active] ?? 0;
  url.searchParams.set("events", "1");

  for (;;) {
    url.searchParams.set("after", String(after));
    const response = await fetchEvents(url, {
      headers: { Authorization: `Bearer ${secret}` },
      redirect: "error",
      cache: "no-store",
      signal: AbortSignal.timeout(10_000)
    });
    if (!response.ok) throw new Error(`公网打开追踪事件读取失败（HTTP ${response.status}）`);
    const { events, feed_id: feedId } = pageSchema.parse(await response.json());
    let last = after;
    for (const event of events) {
      if (event.seq <= last) throw new Error("公网打开追踪事件序号未递增");
      last = event.seq;
    }
    const next = await db.transaction(async (tx) => {
      const trx = tx as unknown as Db;
      await trx.insert(settings).values({ key, value: 0 }).onConflictDoNothing();
      const [cursor] = await trx.select().from(settings).where(eq(settings.key, key)).for("update");
      const state = cursorsSchema.parse(cursor!.value);
      if (!feedId && typeof state !== "number") throw new Error("公网打开追踪端点缺少已启用的数据源标识");
      const committed = typeof state === "number" ? state : state.positions[feedId!] ?? 0;
      if (committed < after || committed > last) return { after: committed, retry: true };
      if (committed === last && (!feedId || (typeof state !== "number" && state.active === feedId))) {
        return { after: committed, retry: false };
      }
      const pending = events.filter((event) => event.seq > committed);
      const trackingIds = [...new Set(pending.map((event) => event.id))];
      const matched = trackingIds.length
        ? await trx.select().from(messages).where(and(inArray(messages.tracking_id, trackingIds), eq(messages.is_test, false)))
        : [];
      const byTrackingId = new Map(matched.map((row) => [row.tracking_id, row]));
      for (const event of pending) {
        const message = byTrackingId.get(event.id);
        if (!message) continue;
        const trimmedIp = event.ip?.trim();
        const ip = trimmedIp && isIP(trimmedIp) ? trimmedIp : undefined;
        const parsedTs = event.ts ? new Date(event.ts) : new Date();
        const now = Number.isNaN(parsedTs.getTime()) ? new Date() : parsedTs;
        await recordOpen(trx, message, { ip, userAgent: event.ua ?? "", now });
      }
      const positions = typeof state === "number" ? {} : state.positions;
      const value = feedId ? { active: feedId, positions: { ...positions, [feedId]: last } } : last;
      await trx.update(settings).set({ value }).where(eq(settings.key, key));
      return { after: last, retry: false };
    });
    after = next.after;
    if (!next.retry && events.length < pageSize) return;
  }
}
