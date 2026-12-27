#!/usr/bin/env bash
# Nelsis monitoring agent. Optional. Run it on YOUR server (not ours) to report CPU, memory, disk, network and
# NVIDIA GPU figures to your Nelsis Cloud dashboard. It only sends numbers; it never receives or runs instructions.
#
# Install:   sudo install -m 0755 nelsis-agent.sh /usr/local/bin/nelsis-agent
#            echo 'NELSIS_AGENT_TOKEN=nca_...' | sudo tee /etc/nelsis-agent.env && sudo chmod 600 /etc/nelsis-agent.env
#            then run it every minute from cron:  * * * * * . /etc/nelsis-agent.env; /usr/local/bin/nelsis-agent
# Needs: bash, curl, awk, df. GPU figures need nvidia-smi (NVIDIA driver installed).
set -euo pipefail
: "${NELSIS_AGENT_TOKEN:?set NELSIS_AGENT_TOKEN to the token shown once on the server page}"
ENDPOINT="${NELSIS_AGENT_ENDPOINT:-https://api.nelsis.cloud/api/v1/agent/report}"

# CPU: busy share over one second, from /proc/stat.
read -r _ u1 n1 s1 i1 w1 q1 sq1 _ < /proc/stat; sleep 1; read -r _ u2 n2 s2 i2 w2 q2 sq2 _ < /proc/stat
busy=$(( (u2+n2+s2+q2+sq2) - (u1+n1+s1+q1+sq1) )); idle=$(( (i2+w2) - (i1+w1) ))
cpu=$(awk -v b="$busy" -v i="$idle" 'BEGIN{t=b+i; printf "%.1f", (t>0 ? 100*b/t : 0)}')
mem_total=$(awk '/MemTotal/{printf "%d", $2/1024}' /proc/meminfo)
mem_avail=$(awk '/MemAvailable/{printf "%d", $2/1024}' /proc/meminfo)
disk_used=$(df -BG --output=used / | tail -1 | tr -dc '0-9')
net=$(awk -F'[: ]+' '$2 !~ /^(lo|docker|veth|br-)/ && NR>2 {i+=$3; o+=$11} END{printf "%d %d", i, o}' /proc/net/dev)
net_in=${net% *}; net_out=${net#* }

gpus="[]"
if command -v nvidia-smi >/dev/null 2>&1; then
  gpus=$(nvidia-smi --query-gpu=index,utilization.gpu,memory.used,memory.total,temperature.gpu,power.draw --format=csv,noheader,nounits 2>/dev/null |
    awk -F', *' 'BEGIN{printf "["} {printf "%s{\"index\":%d,\"utilization_pct\":%s,\"vram_used_mb\":%d,\"vram_total_mb\":%d,\"temperature_c\":%d,\"power_w\":%d}", (NR>1?",":""), $1, $2, $3, $4, $5, $6} END{printf "]"}')
fi

curl -fsS --max-time 20 -X POST "$ENDPOINT" -H "Authorization: Bearer ${NELSIS_AGENT_TOKEN}" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d "{\"cpu_pct\":${cpu},\"mem_used_mb\":$((mem_total-mem_avail)),\"mem_total_mb\":${mem_total},\"disk_used_gb\":${disk_used},\"net_in_bytes\":${net_in},\"net_out_bytes\":${net_out},\"gpus\":${gpus}}" >/dev/null
