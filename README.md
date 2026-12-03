# Scriptvise for OJS

A generic plugin for **Open Journal Systems 3.4 and 3.5** that lets a journal check submission files for
**plagiarism and AI-generated text** with [Scriptvise](https://scriptvise.com), right beside each file in the editorial
workflow.

- Editors see **Check plagiarism** beside every PDF and Word (.docx) file in the Submission, Review and Copyediting
  file lists. One click on **Start Plagiarism + AI Detection** sends the file to Scriptvise.
- The dialog follows the check and then shows two separate results: the **similarity** score with the top matching
  sources, and the **AI detection** share with Scriptvise's statement on how to read it. **Download report (PDF)**
  streams the full report from Scriptvise.
- Editors see no prices and never pay. The checks are paid from the publisher's **prepaid Scriptvise credit**
  (see [Costs](#costs-and-third-party-service)). A journal manager can instead require editors to confirm the price
  before each check.
- **Authors** can get a **Check plagiarism** link beside their own files that sends them to scriptvise.com, where they
  check and pay themselves. Nothing is sent from OJS and the journal is not charged. A journal manager can switch it off.

## Costs and third-party service

This plugin connects OJS to **Scriptvise**, a paid service operated by SASACO L.L.C-FZ. To use it, the publisher needs:

- a **Scriptvise publisher account** (free to create at scriptvise.com), and
- **prepaid credit** in that account. An administrator adds credit by card at scriptvise.com: at least US$200 the first
  time, from US$50 after that. Each purchase can be used for 12 months and is not refundable.

Each check is paid from that credit at Scriptvise's public price for **Plagiarism + AI Detection** (US$9.99 for up to
5,000 words, then US$0.02 per further 10 words, up to 60,000 words; see scriptvise.com/pricing for current prices).
When the credit is too low, Scriptvise refuses the check before anything is sent or charged, and the editor sees
Scriptvise's message. Getting a price is free. A failed check is not charged. The same file checked again by the same
organisation within 30 days reuses the earlier report at no charge.

## What leaves your OJS

| When | What is sent to Scriptvise (https://scriptvise.com) |
|---|---|
| Connecting the journal | An OAuth 2.0 sign-in (authorization code with PKCE); an administrator of the Scriptvise organisation approves it at Scriptvise. |
| An editor starts a check | The submission file (PDF or .docx, up to 25 MB), its name, size and SHA-256, and for Word files an estimated word count. Scriptvise scans it with its plagiarism and AI-detection provider (Copyleaks). |
| Reading results | Only the check's ID. Reports are not copied into OJS: each download streams the PDF from Scriptvise and verifies its SHA-256. |

With the default one-click setup nothing is sent when the dialog is opened. If editors must confirm prices, opening it
asks Scriptvise for the price (the file's name, size, SHA-256 and word estimate only, not the file). Nothing is sent
when authors use their link, or for reviewers and other users.
Scriptvise deletes the uploaded file when the check finishes and keeps the report for 90 days or until it is deleted
(**Delete report** in the dialog). See Scriptvise's [privacy policy](https://scriptvise.com/privacy) and
[terms](https://scriptvise.com/terms).

Stored in OJS: the plugin's settings per journal (environment, client ID, client secret, webhook secret, OAuth
tokens) in `plugin_settings`, as plain text like other plugins' credentials, so protect database access and backups;
and one row per check in the table `scriptvise_checks` (file version, SHA-256, price, status, score summary; no
manuscript text and no report files).

## Requirements

| | |
|---|---|
| OJS | 3.4.0-x (PHP 8.0+) or 3.5.0-x (PHP 8.2+), served over **HTTPS**. OJS 3.3 is not supported. |
| PHP extensions | `curl`, `openssl`, `zip`, `xmlreader`: all already needed by OJS. No other libraries; the plugin uses OJS's own HTTP client (Guzzle). |
| Network | The OJS server must reach `https://scriptvise.com` over HTTPS. Optional: Scriptvise must reach the OJS site for instant status notifications (webhook). |
| Scriptvise | A publisher account with prepaid credit (see above). |

## Install

1. In OJS, as site administrator or journal manager: **Settings → Website → Plugins → Plugin Gallery**, find
   **Scriptvise** and install it. Or download `scriptvise-<version>.tar.gz` from this repository's
   [releases](../../releases) (or scriptvise.com/ojs-plugin) and use **Upload a New Plugin**.
2. Tick **Scriptvise** in the list of Generic Plugins to enable it for the journal.

To update, as site administrator: Plugins → the arrow beside Scriptvise → **Upgrade**, and upload the new file.
Settings, the connection and earlier checks are kept.

## Set up (once per journal)

1. Open the plugin's **Settings**. Near the bottom it shows **this OJS site's address** (OJS's `base_url`).
2. At scriptvise.com, as an administrator of your publisher account: **Organisations → Your OJS sites**, register the
   site with that address. Scriptvise shows a client ID (`svc_live_…`), a client secret and a webhook secret once.
3. Back in the plugin settings: choose **Production**, paste the three values, and **Save**.
4. Open Settings again and click **Connect to Scriptvise**. Sign in as the publisher account's administrator, choose the
   organisation and click **Allow**. OJS shows "Connected to <organisation>". Connecting is the publisher's agreement
   that editors' checks are paid from its prepaid credit; the settings page says so next to the button.

The return address is always `<base_url>/index.php/index/scriptvise/callback` and the notification address
`<base_url>/index.php/index/scriptvise/webhook`, also on sites that hide `index.php` in their links. One registration
serves every journal on the site. **Sandbox** (client IDs `svc_test_…`, on Scriptvise's test site) uses test prices and
labelled TEST reports, for trying the plugin without cost.

## Who can do what

| | Order checks, see results, download, delete | Settings and connection | Author link to scriptvise.com |
|---|---|---|---|
| Journal managers, site administrators | yes | yes | |
| Editors assigned to the submission | yes | | |
| Authors of the submission | no | | yes (if switched on) |
| Reviewers, assistants, others | no | | |

All actions check OJS's own access rules for the file (`SubmissionFileAccessPolicy`), every state-changing request
needs OJS's CSRF token, and webhooks are accepted only with a valid HMAC-SHA256 signature less than 5 minutes old.

## Security

Please report security problems privately to **support@scriptvise.com** (see [SECURITY.md](SECURITY.md)), not in a
public issue.

## Development

```
scriptvise/          the plugin (what OJS installs)
tests/unit/run.php   unit tests: API client, error handling, retries, webhook signatures, PKCE, word estimate
scripts/package.sh   builds dist/scriptvise-<version>.tar.gz from the committed tree (git archive)
```

Unit tests need an OJS 3.4 or 3.5 folder for its vendor libraries: `php tests/unit/run.php /path/to/ojs`.
The plugin was also tested end to end on OJS 3.4.0-12 and 3.5.0-6 against the Scriptvise sandbox.

## Versions

| Version | Date | Changes |
|---|---|---|
| 1.0.2.0 | 3 Dec 2026 | Checks are paid from the publisher's prepaid Scriptvise credit (wording); the AI share shows one decimal. |
| 1.0.1.0 | 26 Nov 2026 | Report downloads retry passing faults before showing a message. |
| 1.0.0.0 | 26 Nov 2026 | First release. |

## Licence

GNU General Public License v3 (see [LICENSE](LICENSE)). Copyright (c) 2026 SASACO L.L.C-FZ.
