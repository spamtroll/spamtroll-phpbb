# Spamtroll for phpBB

Real-time spam detection for phpBB 3.3.x forums, powered by the
[Spamtroll](https://spamtroll.io) anti-spam API.

The extension scans:

- new forum posts (replies and topics)
- user registrations

Verdicts come from the central Spamtroll service over HTTPS. By default the
API's `status` field decides: **blocked** content has its posting (or
registration) refused with a localised error message, **suspicious** content
uses the same mechanism, and **safe** content passes. Boards that want the
legacy score-based classification can enable the local thresholds option in
the ACP. The rest is left to the board moderators via the regular phpBB
tooling.

## Scan limits

See [Limits and quotas](https://spamtroll.io/faq#limits) for current scan allowances, reset times and
request limits.

## Requirements

- phpBB 3.3.x; phpBB 4 compatibility has not been verified
- PHP 8.2+
- The `curl` and `json` PHP extensions
- A phpBB platform API key from the [Spamtroll setup wizard](https://spamtroll.io/dashboard/setup)

## Installation

### From a release archive (recommended)

Download the ZIP from the
[Spamtroll website](https://spamtroll.io/download/spamtroll-phpbb.zip) and
extract it into your board’s `ext/` directory.

```sh
unzip spamtroll-phpbb.zip -d /path/to/phpbb/ext/
```

Check for `ext/spamtroll/phpbb/ext.php` and
`ext/spamtroll/phpbb/vendor/autoload.php`. The archive contains its production
dependencies.

Then enable the extension in the ACP under
**Customise → Manage extensions → Spamtroll Anti-Spam → Enable**.

### From source

```bash
cd /path/to/phpbb/ext/
mkdir -p spamtroll && cd spamtroll
git clone https://github.com/spamtroll/spamtroll-phpbb.git phpbb
cd phpbb && composer install --no-dev --optimize-autoloader
```

Enabling the extension **before** `composer install` has run will fatal: the
`Spamtroll\Sdk\*` classes come from `vendor/` and phpBB has no way to fetch
them itself.

## Configuration

Open **ACP → Extensions → Spamtroll Settings**, paste the platform key and
click **Submit**. Use **Test connection** with the saved settings.

| Setting | Default | Description |
|---|---|---|
| API key | _(empty)_ | Your Spamtroll platform API key. Required. |
| Timeout (s) | `5` | HTTP timeout per request. |
| Use local score thresholds | off | Off by default: the API verdict (`blocked`, `suspicious`, `safe`) decides. Turn on to classify content with the two normalised score thresholds below instead; content the API marks `blocked` is still blocked. |
| Spam threshold | `0.70` | Only used when local score thresholds are enabled: normalised score (0–1) at and above which content is blocked. |
| Suspicious threshold | `0.40` | Only used when local score thresholds are enabled: normalised score (0–1); rejects posts; registrations are allowed below the spam threshold. |
| Check posts | on | Scan new posts. |
| Check registrations | on | Scan new user registrations. |
| Log retention (days) | `30` | How long to keep entries in `phpbb_spamtroll_log`. |

## Verify the first scan

After **Test connection** passes, post a benign topic with a regular forum
account and check for the first scan in the Spamtroll dashboard. Use distinct
test content when exercising registrations.

Use the dashboard to inspect individual scans. The ACP settings panel reports
connection tests and recent quota skips. phpBB’s native **Spam** reports and
moderator actions are recorded by the forum.

## Fail-open

If Spamtroll is unreachable or returns an HTTP error, phpBB can accept the
submission without a spam check. The extension logs the failure and makes
one scan attempt within the configured timeout. A 200 response that carries
no verdict (for example an empty body, HTML from a proxy, or JSON without a
`status`) is also treated as unscanned: the submission passes and nothing is
recorded in the audit log as a clean scan.

## Data flow

For posts, the extension sends the text, username and client IP to the
[Spamtroll API](https://api.spamtroll.io/api/v1). Registration checks send the
username, email address and client IP. Private messages stay on the board.
The local audit table stores a content excerpt, verdict, score, symbols, IP and
username. Raw excerpts and author metadata require appropriate retention and
access controls. The service has its own [privacy policy](https://spamtroll.io/privacy)
and [terms](https://spamtroll.io/terms).

## Building and directory publication

Run `bash build/build-package.sh`, then `python3 build/verify-package.py`.
The build uses the committed Composer lock and creates a ZIP plus SHA-256 sidecar
under ignored `dist/`. Run `python3 build/check-epv.py PATH_TO_OFFICIAL_EPV`
to validate the exact archive layout using phpBB's validator.
Publication evidence and the prepared directory description are in
[PUBLICATION.md](PUBLICATION.md). A GitHub release is separate from phpBB
Customisation Database acceptance.

## License

Released under the GNU General Public License, version 2 only
(GPL-2.0-only) — the license required by phpBB extensions. See `LICENSE` in the source and `license.txt` in the installed ZIP.
