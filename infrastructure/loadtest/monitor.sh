#!/bin/bash
C=$1; P=$(redis-cli --scan --pattern '*queues:whatsapp-send' | head -1 | sed 's/queues:whatsapp-send//')
while true; do
  row=$(mysql -N -B wme -e "SELECT status, recipient_count, submitted_count, delivered_count, read_count, failed_count FROM campaigns WHERE id=$C")
  wh=$(mysql -N -B wme -e "SELECT COUNT(*) FROM whatsapp_webhook_events WHERE processing_status IN ('pending','processing')")
  echo "$(date +%H:%M:%S) campaign[$row] send_q=$(redis-cli llen ${P}queues:whatsapp-send) webhook_q=$(redis-cli llen ${P}queues:webhooks) webhook_backlog=$wh load=$(cut -d' ' -f1 /proc/loadavg)"
  sleep 15
done
