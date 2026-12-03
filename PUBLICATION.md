# phpBB Customisation Database submission

Checked 2026-12-03 in Safari. The submission and forum text below are drafts awaiting publisher approval.

## Release and verification

- Submit the v1.0.0 installable ZIP, which extracts to `spamtroll/phpbb/` under the board's `ext/` directory. The [Spamtroll website download](https://spamtroll.io/download/spamtroll-phpbb.zip) must serve the same archive before submission.
- Verify the v1.0.0 build with `build/verify-package.py` and the [official EPV](https://www.phpbb.com/extensions/epv/). The archive includes `composer.json`, `ext.php`, GPL-2.0-only `license.txt` and the locked MIT-licensed Spamtroll PHP SDK v0.9.3.
- phpBB 3.3.19 on PHP 8.2.36 accepted test posts when a local API fixture timed out or returned HTTP 503. It rejected a test post after receiving a spam verdict. Upgrading from v0.1.3 removed the obsolete settings and kept the API key. The screenshots use synthetic data.

## phpBB requirements

The [Extension Validation Policy](https://www.phpbb.com/extensions/rules-and-policies/validation-policy/) calls for a stable, semantically versioned package, lowercase alphanumeric vendor and extension names in the ZIP layout, GPL v2 licensing, a root `license.txt`, a contribution name matching Composer's display name, and disclosure of a higher PHP minimum in both the description and validator notes.

The policy generally prohibits transmitting private information to an external server and considers exceptions individually. This extension's remote data flow needs that review. The [Extension Customisations Team's public guidance on a comparable service](https://www.phpbb.com/community/viewtopic.php?t=2676571) calls for visitor-facing disclosure in addition to the extension and ACP description. Disclosures are part of the review. The ACP exposes separate switches for post and registration checks.

The [Extensions in Development rules](https://www.phpbb.com/extensions/rules-and-policies/development-rules/) describe a separate feedback topic for release candidates, with an appropriate prefix and a public download link. Screenshots are optional under those forum rules. The signed-in contribution and revision forms still need to be checked for their exact fields, accepted ZIP filenames, screenshot count and size limits, and any separate forum topic requirement.

## Draft A — Customisation Database entry

| Field | Proposed value |
| --- | --- |
| Contribution name | Spamtroll Anti-Spam |
| Extension namespace | `spamtroll/phpbb` |
| Version | 1.0.0 |
| Type | Extension |
| Tested phpBB version | 3.3.19 |
| PHP requirements | PHP 8.2 or newer, with cURL and JSON |
| License | GPL-2.0-only |
| Website | https://spamtroll.io/ |
| Source and installation instructions | https://github.com/spamtroll/spamtroll-phpbb |
| Support | https://github.com/spamtroll/spamtroll-phpbb/issues |
| Package to upload | `spamtroll_phpbb_1.0.0.zip` |
| Download | https://spamtroll.io/download/spamtroll-phpbb.zip |

### Contribution description

Spamtroll Anti-Spam checks new posts and registrations for spam. It uses the Spamtroll API, so you'll need a Spamtroll account and a platform API key. In the ACP, you can choose what to scan, adjust the score thresholds and set how long to keep the scan log. If the API is down or you reach your scan limit, phpBB can still accept submissions without a spam check.

For posts, Spamtroll receives the text, username and IP address. For registrations, it receives the username, email address and IP address. The local log keeps a short excerpt, author details and the scan result. Please explain what the extension sends in your board's privacy notice before turning on scans. See the [Spamtroll privacy policy](https://spamtroll.io/privacy) for details.

Version 1.0.0 was tested on phpBB 3.3.19. It needs PHP 8.2 or newer with cURL and JSON and is licensed under GPL-2.0-only.

### Notes for validators, if the form provides a field

Hi, I'd like to submit Spamtroll Anti-Spam 1.0.0 to the Customisation Database. Could you review it under the case-by-case exception in your privacy rules? For posts, we send the text, username and IP address to our API. For registrations, we send the username, email address and IP address. If you'd like us to change what we send or what we tell forum users, please let me know.

The ZIP passed EPV without any issues. It needs PHP 8.2 or newer with cURL and JSON. Thanks for taking a look.

## Draft B — Extensions in Development topic

**Subject**

`[3.3][RC] Spamtroll Anti-Spam 1.0.0`

**Body**

I'd like feedback on Spamtroll Anti-Spam ahead of a submission to the Customisation Database. The extension scans new topics, replies and registrations through the Spamtroll anti-spam API. In the ACP you can choose which submission types to scan, adjust score thresholds and set the local log retention. When the API is unavailable or the scan quota is exhausted, the board lets submissions proceed without a scan.

The extension requires a Spamtroll account and platform API key. Post checks send the text, username and IP address to the API. Registration checks send the username, email address and IP address. The local log keeps a content excerpt, author information and the scan result. The service privacy policy is at https://spamtroll.io/privacy.

We would welcome feedback from the Extension Customisations Team on visitor-facing disclosures and controls for a case-by-case privacy review. The screenshots show the ACP settings, a rejected test post and a quota skip recorded in the ACP. They were captured on a local board using synthetic submissions and scanner responses.

Version 1.0.0 is licensed under GPL-2.0-only and was tested on phpBB 3.3.19. It requires PHP 8.2 or newer with cURL and JSON. Download the installable ZIP from https://spamtroll.io/download/spamtroll-phpbb.zip and follow the instructions at https://github.com/spamtroll/spamtroll-phpbb.

### Screenshots proposed for both drafts

1. [ACP settings](docs/screenshots/acp-settings.png) — scanner options and per-source switches.
2. [Blocked post](docs/screenshots/blocked-post.png) — the rejection displayed in the phpBB editor.
3. [Quota skip in the ACP](docs/screenshots/quota-skip-log.png) — the diagnostic shown after the simulated quota limit.

## Submission record

- Contribution or revision URL and status: pending.
- Forum topic URL and status: pending.
