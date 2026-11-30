# Public 1×1 open tracking pixel

When Mailqivo runs on a local machine without a public IP, recipients' email clients cannot reach `127.0.0.1` directly. Deploy `ops/public-tracking/index.php` on any public HTTPS host (for example, alongside `unsubscribe/index.php`) so Mailqivo can embed a signed 1×1 transparent GIF pixel in outgoing emails and pull open events back over HTTPS.

## 1. Deploy the PHP collector

1. Enable PHP 8+ with PDO SQLite on the HTTPS virtual host. Upload [ops/public-tracking/index.php](../ops/public-tracking/index.php) to your public HTTPS site (e.g. `https://www.example.com/tracking/index.php`).
2. Generate a random shared secret of at least 32 bytes:
   ```sh
   openssl rand -hex 32
   ```
3. Configure the secret either via environment variables (`TRACKING_SHARED_SECRET`, optional `TRACKING_DB_PATH`, optional `TRACKING_TRUST_PROXY=1`) or by creating an adjacent `config.php` next to `index.php`:
   ```php
   <?php
   return [
     'secret' => 'your-at-least-32-byte-secret',
     'db_path' => '/var/lib/mailqivo-tracking/tracking.sqlite',
     'trust_proxy' => false,
   ];
   ```
4. Create the database directory outside the web root and grant the PHP service account write access. Block direct HTTP access to `data/` and `config.php` in your web server (Nginx / Apache) so the SQLite database and shared secret are never downloadable:
   ```nginx
   location ~ ^/tracking/(data/|config\.php$) {
       deny all;
       return 404;
   }
   ```

## 2. Configure Mailqivo

Add the paired variables to your private `.env` file and restart Mailqivo (`ROLE=all` or `worker`):

```env
TRACKING_PUBLIC_URL=https://www.example.com/tracking/index.php
TRACKING_SHARED_SECRET=your-at-least-32-byte-secret
```

## 3. How it works

1. When sending a campaign with `track_opens = true`, Mailqivo embeds `<img src="https://.../tracking/index.php?t=<payload>.<hmac>" width="1" height="1" ...>` before `</body>`.
2. When a recipient opens the email and loads images, `index.php` verifies the HMAC-SHA256 signature, records `(tracking_id, ts, ip, ua)` in SQLite, and always returns a 43-byte transparent 1×1 GIF (`200 OK`, `Cache-Control: no-store`).
3. Every 60 seconds, Mailqivo's background scheduler calls `GET {TRACKING_PUBLIC_URL}?events=1&after={cursor}` with `Authorization: Bearer {TRACKING_SHARED_SECRET}` and commits the open events and feed cursor together in local PostgreSQL. Each collector database has its own feed identifier. Classification uses the event time and the same machine-open rules as `/t/o/:tracking_id.gif`.

## Generate a signed pixel

This Node.js example generates the same token as the [Mailqivo sender](../apps/server/src/mail/tracking.ts). Run it on the sending server. Set `TRACKING_SHARED_SECRET` in the environment to the same secret as the [PHP collector](../ops/public-tracking/index.php). Replace the example domain with your own HTTPS domain. In a campaign, pass the recipient message’s stored `tracking_id` so the worker can attribute the event.

```js
import { createHmac } from "node:crypto";

function openPixelHtml(trackingId, endpoint, secret) {
  if (!secret || Buffer.byteLength(secret, "utf8") < 32) {
    throw new Error("Set TRACKING_SHARED_SECRET to at least 32 bytes");
  }
  const url = new URL(endpoint);
  if (url.protocol !== "https:") throw new Error("Use a public HTTPS endpoint");
  const payload = Buffer.from(JSON.stringify({ v: 1, id: trackingId })).toString("base64url");
  const signature = createHmac("sha256", secret).update(payload).digest("base64url");
  url.searchParams.set("t", payload + "." + signature);
  const src = url.href.replaceAll("&", "&amp;").replaceAll('"', "&quot;");
  return '<img src="' + src + '" width="1" height="1" alt="">';
}

console.log(openPixelHtml(
  "00000000-0000-4000-8000-000000000001",
  "https://tracking.example.org/tracking/index.php",
  process.env.TRACKING_SHARED_SECRET
));
```

## Verify delivery and reporting

Use a dedicated campaign and a recipient mailbox you control. Enable open tracking and send through the normal campaign flow. Inspect the received HTML for one signed pixel URL on your HTTPS host. With tracking disabled, the HTML must contain no Mailqivo pixel. Previewing a draft must not load a tracking URL.

Load the signed pixel and confirm the server returns a 43-byte GIF with Cache-Control set to no-store. Check the event feed and wait for the worker to sync. A test send is excluded from campaign statistics. Two human opens of one delivered message count as one opened message and two hourly events. A matching machine user agent or a load within ten seconds of sending is recorded as suspected and excluded from the default open rate.
