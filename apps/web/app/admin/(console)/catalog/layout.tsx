import { requireStaff } from "@/lib/auth/session";
import { CatalogTabs } from "./CatalogTabs";

export default async function CatalogLayout({ children }: { children: React.ReactNode }) {
  await requireStaff("catalog.view");
  return <><CatalogTabs />{children}</>;
}
