import { ImageResponse } from "next/og";
import { readFileSync } from "node:fs";
import { join } from "node:path";

// Official lockup (light-on-dark variant) embedded as a data URL: no network fetch at build time.
const LOGO = `data:image/png;base64,${readFileSync(join(process.cwd(), "public/brand/nelsis-logo-dark.png")).toString("base64")}`;

/* Branded 1200×630 social preview. Uses the default font (no network fetch at build time). */
export const ogSize = { width: 1200, height: 630 };

export function ogImage({ eyebrow, title }: { eyebrow: string; title: string }) {
  return new ImageResponse(
    (
      <div style={{ width: "100%", height: "100%", display: "flex", flexDirection: "column", justifyContent: "space-between", padding: 72, background: "#070a1a", color: "#eef0fb", position: "relative" }}>
        <div style={{ position: "absolute", right: -120, top: -160, width: 640, height: 640, borderRadius: 640, background: "radial-gradient(closest-side, rgba(122,75,255,0.55), rgba(7,10,26,0))", display: "flex" }} />
        <div style={{ display: "flex" }}>
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src={LOGO} width={300} height={91} alt="" />
        </div>
        <div style={{ display: "flex", flexDirection: "column", gap: 20, maxWidth: 920 }}>
          <span style={{ fontSize: 26, color: "#a687ff", textTransform: "uppercase", letterSpacing: 4 }}>{eyebrow}</span>
          <span style={{ fontSize: 64, fontWeight: 700, lineHeight: 1.08, letterSpacing: -1.5 }}>{title}</span>
        </div>
        <div style={{ display: "flex", gap: 10 }}>
          {["#6927ee", "#7a4bff", "#5cc8f0", "#fbbf4d"].map((c) => <div key={c} style={{ width: 72, height: 10, borderRadius: 10, background: c, display: "flex" }} />)}
        </div>
      </div>
    ),
    ogSize
  );
}
