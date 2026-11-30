import { createHmac } from "node:crypto";
import type { Config } from "../config.ts";

// SPEC-GAP: 本机无公网 IP 时，打开追踪复用公网 HTTPS 1×1 像素端点 + 游标同步机制（与 UNSUBSCRIBE_PUBLIC_URL 对称）。
export type TrackingConfig = Pick<Config, "TRACKING_PUBLIC_URL" | "TRACKING_SHARED_SECRET" | "MAIL_PUBLIC_BASE_URL">;

export function isOpenTrackingConfigured(config: TrackingConfig): boolean {
  return Boolean((config.TRACKING_PUBLIC_URL && config.TRACKING_SHARED_SECRET) || config.MAIL_PUBLIC_BASE_URL);
}

/** 生成用于打开追踪的 1×1 像素 URL；外部公网端点优先，其次使用 MAIL_PUBLIC_BASE_URL 内置端点。 */
export function openPixelUrl(config: TrackingConfig, trackingId: string): string | undefined {
  if (config.TRACKING_PUBLIC_URL && config.TRACKING_SHARED_SECRET) {
    const payload = Buffer.from(JSON.stringify({ v: 1, id: trackingId })).toString("base64url");
    const signature = createHmac("sha256", config.TRACKING_SHARED_SECRET).update(payload).digest("base64url");
    const url = new URL(config.TRACKING_PUBLIC_URL);
    url.searchParams.set("t", `${payload}.${signature}`);
    return url.href;
  }
  if (config.MAIL_PUBLIC_BASE_URL) {
    return `${config.MAIL_PUBLIC_BASE_URL}/t/o/${trackingId}.gif`;
  }
  return undefined;
}
