// Builds lib/geo/world-dots.json: land dots on an equirectangular grid (lat 78..-58),
// from Natural Earth 110m land via the world-atlas package. Run: node scripts/build-world-dots.mjs
import { readFileSync, writeFileSync } from "node:fs";
import { createRequire } from "node:module";
import { feature } from "topojson-client";
import { geoContains } from "d3-geo";

const require = createRequire(import.meta.url);
const topo = JSON.parse(readFileSync(require.resolve("world-atlas/land-110m.json"), "utf8"));
const land = feature(topo, topo.objects.land);
const W = 1000, H = 420, LAT_TOP = 78, LAT_BOTTOM = -58, STEP = 9; // px between dots
const dots = [];
for (let y = STEP / 2; y < H; y += STEP) {
  for (let x = STEP / 2; x < W; x += STEP) {
    const lon = (x / W) * 360 - 180;
    const lat = LAT_TOP - (y / H) * (LAT_TOP - LAT_BOTTOM);
    if (geoContains(land, [lon, lat])) dots.push([Math.round(x * 10) / 10, Math.round(y * 10) / 10]);
  }
}
writeFileSync(new URL("../lib/geo/world-dots.json", import.meta.url), JSON.stringify({ width: W, height: H, latTop: LAT_TOP, latBottom: LAT_BOTTOM, step: STEP, dots }));
console.log("dots:", dots.length);
