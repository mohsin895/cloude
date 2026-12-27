import type { Metadata } from "next";
import { Showcase } from "./Showcase";
import { pageMetadata } from "@/lib/seo";

export const metadata: Metadata = pageMetadata({ title: "Design system", description: "NELSIS CLOUD design system components.", path: "/design-system", noindex: true });

export default function DesignSystemPage() {
  return <Showcase />;
}
