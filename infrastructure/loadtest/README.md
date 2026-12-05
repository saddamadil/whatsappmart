# Load test scripts

Only for a stack running in mock mode (`WHATSAPP_HTTP_FAKE=true`): nothing here talks to Meta.

- `meta_sim.py SECRET PHONE_NUMBER_ID CAMPAIGN_ID LIMIT` plays Meta: for each message the campaign sends, it posts a signed "delivered" webhook (and "read" for half) to `http://localhost:8080/webhooks/whatsapp` from 24 parallel connections. `SECRET` is `META_APP_SECRET` from `.env`. Needs the `mysql` client with access to the database.
- `monitor.sh CAMPAIGN_ID` prints campaign counters, queue depths and the webhook backlog every 15 seconds.

Results and method: `docs/LOAD_TEST.md`.
