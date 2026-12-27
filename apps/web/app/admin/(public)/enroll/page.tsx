import type { Metadata } from "next";
import { cookies } from "next/headers";
import { redirect } from "next/navigation";
import { AuthShell } from "@/components/auth/AuthShell";
import { EnrolForm } from "./EnrolForm";

export const metadata: Metadata = { title: "Set up two-factor authentication", robots: { index: false, follow: false } };

export default async function EnrolPage() {
  if (!(await cookies()).get("ncl_admin_enrol")) redirect("/admin/login?expired=1");
  return <AuthShell title="Set up two-factor authentication" subtitle="Required before you can use the admin console."><EnrolForm /></AuthShell>;
}
