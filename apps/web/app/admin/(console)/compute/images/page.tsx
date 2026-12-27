import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { ActionButton } from "@/components/admin/EntityForm";
import { ComputeNav } from "@/components/admin/ComputeNav";
import { Pager, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { StaffImage } from "@/lib/compute/staff";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Images" };
export const dynamic = "force-dynamic";

export default async function Images({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("services.view");
  const q = await searchParams;
  const res = await backend<StaffImage[]>(`/staff/compute/os-templates${q.page ? `?page=${encodeURIComponent(q.page)}` : ""}`, { auth: "staff" });
  const manage = me.permissions.includes("compute.manage");
  return (
    <>
      <PageHeader title="Images" description="Operating systems and GPU driver images read from each provider. New images arrive switched off: choose which ones customers can order or reinstall." />
      <ComputeNav active="/admin/compute/images" />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Images" head={["Image", "Type", "Driver", "Provider reference", "Offered", ""]} empty="No images. Use Sync images on a provider account.">
            {res.data.map((i) => (
              <tr key={i.id} data-testid="compute-image"><td>{i.name}</td><td>{i.kind === "gpu_driver" ? "GPU driver" : i.family}</td><td>{i.driver_version ? `${i.driver_version}${i.cuda_version ? ` · CUDA ${i.cuda_version}` : ""}` : "—"}</td>
                <td className="type-mono-sm">{i.provider_ref}</td><td><Badge tone={i.active ? "success" : "neutral"} dot>{i.active ? "yes" : "no"}</Badge></td>
                <td>{manage ? <ActionButton area="compute" path={`os-templates/${i.id}`} method="PATCH" body={{ active: !i.active }} label={i.active ? "Switch off" : "Offer"} /> : null}</td></tr>
            ))}
          </Table>
          <Pager base="/admin/compute/images" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}
