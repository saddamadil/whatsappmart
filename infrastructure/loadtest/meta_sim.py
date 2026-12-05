"""Plays Meta during the load test: for each campaign message the engine sends, posts a signed
'delivered' webhook, and 'read' for half of them, through nginx, from 24 parallel connections."""
import hashlib, hmac, json, os, subprocess, sys, threading, time, urllib.request
from concurrent.futures import ThreadPoolExecutor

SECRET, PNID, CAMPAIGN, LIMIT = sys.argv[1].encode(), sys.argv[2], sys.argv[3], int(sys.argv[4])
URL = os.environ.get("WEBHOOK_URL", "http://localhost:8080/webhooks/whatsapp")
stats = {"posted": 0, "ok": 0, "status": {}}
lock = threading.Lock()

def post(status):
    body = json.dumps({"object": "whatsapp_business_account", "entry": [{"id": "WABA", "changes": [{"field": "messages", "value": {
        "messaging_product": "whatsapp", "metadata": {"display_phone_number": "15550100100", "phone_number_id": PNID}, "statuses": [status]}}]}]}).encode()
    sig = "sha256=" + hmac.new(SECRET, body, hashlib.sha256).hexdigest()
    req = urllib.request.Request(URL, data=body, headers={"Content-Type": "application/json", "X-Hub-Signature-256": sig})
    try:
        code = urllib.request.urlopen(req, timeout=30).status
    except urllib.error.HTTPError as e:
        code = e.code
    except Exception:
        code = 0
    with lock:
        stats["posted"] += 1
        stats["ok"] += code == 200
        stats["status"][code] = stats["status"].get(code, 0) + 1

def fetch(after):
    out = subprocess.run(["mysql", "-N", "-B", "wme", "-e",
        f"SELECT m.id, m.whatsapp_message_id, c.phone_e164 FROM messages m JOIN contacts c ON c.id=m.contact_id WHERE m.campaign_id={CAMPAIGN} AND m.id>{after} ORDER BY m.id LIMIT 5000"],
        capture_output=True, text=True).stdout.strip()
    return [l.split("\t") for l in out.splitlines()] if out else []

last, done, start, idle = 0, 0, time.time(), 0
with ThreadPoolExecutor(max_workers=24) as pool:
    while done < LIMIT and idle < 60:
        rows = fetch(last)
        if not rows:
            idle += 1; time.sleep(2); continue
        idle = 0
        now = int(time.time())
        for mid, wamid, phone in rows:
            if done >= LIMIT: break
            last = int(mid); done += 1
            st = {"id": wamid, "status": "delivered", "timestamp": str(now), "recipient_id": phone.lstrip("+"),
                  "pricing": {"billable": True, "pricing_model": "PMP", "category": "utility"}}
            pool.submit(post, st)
            if done % 2 == 0:
                pool.submit(post, {"id": wamid, "status": "read", "timestamp": str(now + 5), "recipient_id": phone.lstrip("+")})
        time.sleep(0.5)
print(json.dumps({"messages_covered": done, "posted": stats["posted"], "ok": stats["ok"], "codes": stats["status"], "seconds": round(time.time() - start, 1)}))
