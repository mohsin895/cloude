import { ogImage, ogSize } from "@/lib/og";

export const alt = "NELSIS CLOUD: Beyond Hosting. Complete Cloud Infrastructure.";
export const size = ogSize;
export const contentType = "image/png";

export default function Image() {
  return ogImage({ eyebrow: "Hosting · Servers · Domains · Email", title: "Beyond hosting. Complete cloud infrastructure." });
}
