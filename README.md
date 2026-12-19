# zeus-whmcs-module

Official **WHMCS** provisioning server module for the **[Zeus](https://iptvcms.com/zeus)** IPTV & OTT Platform, built against the **Zeus Reseller Product API (`/api/reseller/v1`)**.

## Supported WHMCS Lifecycle Actions

| WHMCS Action | Zeus API Endpoint | Notes |
|---|---|---|
| Test Connection | `GET /api/reseller/v1/me` | Validates Bearer token & reseller status |
| Create Account | `POST /api/reseller/v1/lines` | Sends `Idempotency-Key: whmcs-create-{serviceid}` |
| Renew / Change Package | `POST /api/reseller/v1/lines/{id}/extend` | Atomic credit deduction with daily `Idempotency-Key` |
| Suspend Account | `POST /api/reseller/v1/lines/{id}/disable` | Disables line immediately |
| Unsuspend Account | `POST /api/reseller/v1/lines/{id}/enable` | Re-enables line |
| Change Password | `PATCH /api/reseller/v1/lines/{id}` | Updates subscriber password |
| Terminate Account | `DELETE /api/reseller/v1/lines/{id}` | Deletes line when reseller group permits deletion |
| Kill Active Sessions | `POST /api/reseller/v1/lines/{id}/kill` | Admin custom action button |
| Client Area Overview | `GET /api/reseller/v1/lines/{id}` | Live status, device type, max connections & expiry |

## Requirements

- WHMCS 8.x+ with PHP 8.1+ (`ext-curl`, `ext-json`)
- A self-hosted **Zeus** panel with the Reseller Product API enabled
- A Zeus Reseller Sanctum Bearer token

## Installation

1. Copy `modules/servers/zeus/` into your WHMCS installation at:
   ```text
   <whmcs-root>/modules/servers/zeus/
   ```
2. In WHMCS Admin → **System Settings → Servers → Add New Server**:
   - **Module:** `Zeus IPTV Panel`
   - **Hostname:** Your Zeus panel domain (e.g. `panel.example.com`)
   - **Tick Secure (HTTPS)** when serving over TLS
   - **Access Hash:** Paste your Zeus Reseller API Bearer token
   - Click **Test Connection** to verify (`GET /api/reseller/v1/me`).
3. In **Products/Services → Module Settings**:
   - Select **Zeus IPTV Panel**
   - Enter the numeric **Package ID** from your Zeus reseller packages (`GET /api/reseller/v1/packages`)
   - Choose **Line Type** (`official` or `trial`) and **Device Type** (`m3u`, `mag`, or `enigma`)
4. *(Recommended)* Create two Product Custom Fields on the product:
   - `Zeus Line ID` (**Admin Only**, Text Box) — stores the exact numeric Zeus line ID on creation
   - `MAC Address` (Text Box, shown on order form for `mag` / `enigma` products)

## Idempotency & Credit Safety

Zeus enforces `Idempotency-Key` replay on credit-charging endpoints (`create` and `extend`). If a network timeout causes WHMCS to retry provisioning or renewal, the deterministic key prevents double-charging reseller credits while failed attempts (`402 Insufficient credits`, `422 Validation`) are never cached.

## Running Tests

```bash
php -l modules/servers/zeus/lib/Client.php
php -l modules/servers/zeus/zeus.php
php tests/run.php
```

## Related

- [IPTV CMS / Zeus](https://iptvcms.com/zeus) — Self-hosted IPTV & OTT middleware platform
- [Zeus API & Documentation](https://iptvcms.com/docs)
- [`zeuscms/iptv-load-tester`](https://github.com/zeuscms/iptv-load-tester) — Go MPEG-TS & HLS concurrent load generator
- [`zeuscms/m3u-epg-checker`](https://github.com/zeuscms/m3u-epg-checker) — M3U & XMLTV EPG validator CLI

## License

MIT — see [LICENSE](LICENSE).
