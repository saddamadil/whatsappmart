# Administrator guide

How to use the WhatsApp Marketing Engine day to day. Installation is in `DEPLOYMENT.md`; fixing problems is in `RUNBOOK.md`.

## The rules the engine enforces for you

- **Consent.** Only contacts with a recorded opt-in receive campaigns. "Unknown" consent is never treated as yes.
- **Opt-outs.** A customer who writes STOP (or the other keywords in `config/whatsapp.php`), or taps "Stop promotions", is opted out and suppressed at once. Nothing can be sent to a suppressed number.
- **US numbers.** Meta does not deliver marketing templates to +1 numbers at present, so marketing campaigns leave them out automatically. Utility templates still go to them.
- **The 24-hour window.** In the inbox you can type freely only within 24 hours of the customer's last message. After that, only an approved template.
- **Meta's limits.** Sending never goes above your messages-per-second setting or Meta's 24-hour limit for your number. If a campaign is bigger than today's capacity, the rest waits and goes out as capacity frees up.
- **Manual launch.** Nothing is ever sent without you confirming the exact number of recipients.

## Daily flow

### 1. Check the system (30 seconds)

**Settings > System health** shows the last check (it runs every five minutes): workers, queues, webhooks, the WhatsApp number, disk, backups. Green means go. If you set `ALERT_EMAIL` or `ALERT_WEBHOOK_URL`, you're told when something breaks, so you don't need to look every day.

### 2. Add or update contacts

**Contacts > Import:**
1. Upload a CSV or Excel file (up to 50 MB).
2. Map the columns. Exactly one column must be the phone number.
3. Choose the default country for numbers written without a country code.
4. Choose what to do with numbers that already exist: skip them, or update their details.
5. **Consent:** tick "These contacts opted in" only if you hold evidence, and describe it (for example "Website checkout checkbox, Nov 2026"). Without that, imported contacts have unknown consent and won't receive campaigns.

The import report lists created, updated, duplicate and invalid rows, each with a reason.

### 3. Build the audience

- **Groups** are hand-picked lists.
- **Segments** are saved rules that update by themselves, for example "Industry is Retail, and City is any of Casablanca, Rabat". The editor shows the live count and why anyone is left out.

### 4. Create a campaign

**Campaigns > New campaign**, then four steps:

1. **Audience:** a segment and/or groups, plus optional extra filters.
2. **Template:** only Meta-approved templates are listed. If the template has an image header, paste a public https link to the image.
3. **Personalization:** fill each variable from a contact field (with a fallback such as "there" for missing first names) or with fixed text such as a discount code.
4. **Review and launch:** read every number. If anything is in red, fix it first. Tick the confirmation and launch.

Tips:
- Start each new template with a small test group, then the full audience.
- To send the same campaign again, open it and click **Duplicate**.
- Use the estimate (after setting `WHATSAPP_PRICE_*`) to approve the spend.

### 5. Watch it send

The campaign page refreshes every few seconds: sent, delivered, read, replies, failures, opt-outs. You can **Pause**, **Resume** or **Cancel** at any time. Cancelling stops new sends; messages already sent still report delivery and reads.

If the campaign pauses by itself, the yellow bar explains why: usually an expired token or a template Meta paused. Fix the cause, then **Resume**.

### 6. Answer replies

**Inbox** lists conversations, unread first. Reply inside the 24-hour window, or send a template after it. Click **Mark done** when a conversation is handled; a new message from the customer reopens it.

### 7. Review results

- **Reports:** delivery, read and failure rates, replies, opt-outs, the daily chart and the campaign comparison. Export the comparison as CSV.
- **Reports > Message history:** every message with its delivery events. Export needs your password.
- Final campaign figures settle over about three days, as late read receipts arrive.

## What the statuses mean

| Campaign status | Meaning |
|---|---|
| Draft | Being set up |
| Ready to launch | Checked, nothing blocking |
| Preparing | Taking the audience snapshot (seconds) |
| Sending | Messages going out |
| Paused | Stopped by you, or by the engine (reason shown) |
| Completed | Everyone processed, no failures before Meta |
| Completed with failures | Some messages were refused before Meta accepted them |
| Failed | No message could be sent |
| Cancelled | Stopped by you; already-sent messages keep their statuses |

| Message status | Meaning |
|---|---|
| Accepted / Sending | Meta accepted the request |
| Sent | Meta sent it to WhatsApp |
| Delivered | On the customer's phone |
| Read | Opened (only if the customer allows read receipts) |
| Failed | Not delivered; the reason and Meta's error code are shown |
| Left out | Not sent: no opt-in, opted out, suppressed, invalid number, US marketing rule, or a missing personalization value |

## Common Meta error codes

| Code | Meaning | What to do |
|---|---|---|
| 131049 | Meta chose not to deliver this marketing message (per-user marketing limit, or US numbers) | Nothing; send fewer marketing messages to the same people |
| 131026 | The number can't receive it (no WhatsApp, old app) | Nothing; consider marking the contact invalid |
| 131047 | More than 24 hours since the customer wrote | Use a template |
| 132000 / 132012 | Template parameters don't match | Check the personalization step |
| 132001 | Template not found in that language, or not approved | Sync templates; check WhatsApp Manager |
| 190 | Access token expired or revoked | Replace the token on the WhatsApp connection page |
| 130429 | Rate limit hit | Retried automatically; lower the sending speed if frequent |

## Good practice

- Raise the sending speed (WhatsApp connection page) only while quality stays green.
- Keep marketing to opted-in, recently active contacts: low read rates and blocks lower your quality rating and your messaging limit.
- Watch opt-out rates per campaign in Reports. A rate above about 1% means the audience or message needs rethinking.
