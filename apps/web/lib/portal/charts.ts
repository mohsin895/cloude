const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];

/** "2026-09" → { label: "Sep", long: "September 2026" } (short label gains the year in January). */
export function monthLabel(ym: string): { label: string; long: string } {
  const [y, m] = ym.split("-").map(Number);
  const short = MONTHS[(m ?? 1) - 1] ?? ym;
  return { label: m === 1 ? `${short} ${String(y).slice(2)}` : short, long: `${short} ${y}` };
}

/** ISO time with offset → short axis label and long tooltip label, as written (already in the display timezone). */
export function timeLabel(iso: string, range: string): { label: string; long: string } {
  const m = iso.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);
  if (!m) return { label: iso, long: iso };
  const day = `${Number(m[3])} ${MONTHS[Number(m[2]) - 1]}`;
  return { label: range === "24h" ? `${m[4]}:${m[5]}` : day, long: `${day} ${m[1]}, ${m[4]}:${m[5]}` };
}

export const METRIC_LABEL: Record<string, string> = {
  cpu_percent: "CPU", gpu_percent: "GPU utilisation", ram_used_mb: "Memory used", disk_used_gb: "Disk used", disk_used_mb: "Disk used",
  bandwidth_mbps: "Bandwidth", storage_used_mb: "Mail storage used",
};
