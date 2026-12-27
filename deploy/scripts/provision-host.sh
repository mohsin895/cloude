#!/usr/bin/env bash
# One-time preparation of a fresh Ubuntu 24.04 host. Review before running; it changes the firewall and installs packages.
set -euo pipefail
apt-get update && apt-get install -y ca-certificates curl ufw fail2ban unattended-upgrades openssl
curl -fsSL https://get.docker.com | sh
ufw default deny incoming && ufw default allow outgoing
ufw allow 22/tcp && ufw allow 80/tcp && ufw allow 443/tcp
ufw --force enable
install -d -m 700 /etc/nelsis /var/backups/nelsis
[ -f /etc/nelsis/backup.pass ] || { openssl rand -base64 48 > /etc/nelsis/backup.pass; chmod 600 /etc/nelsis/backup.pass; echo "Backup passphrase created at /etc/nelsis/backup.pass: copy it to your secrets manager NOW."; }
cat > /etc/cron.d/nelsis-backup <<'C'
# Encrypted logical dump every 6 hours; restore check weekly (Sunday 04:00 UTC).
15 */6 * * * root /opt/nelsis/deploy/scripts/backup.sh scheduled >> /var/log/nelsis-backup.log 2>&1
0 4 * * 0 root /opt/nelsis/deploy/scripts/restore-verify.sh >> /var/log/nelsis-restore-verify.log 2>&1
C
echo "next: create deploy/env/*.env from the examples, issue certificates (docs/deployment/deployment-guide.md), then deploy.sh <tag>"
