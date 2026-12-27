import "server-only";
import { backend } from "@/lib/auth/backend";

/** GET from the staff catalog API with the staff session. */
export function staffCatalog<T>(path: string) {
  return backend<T>(`/staff/catalog/${path}`, { auth: "staff" });
}

export type Option = { value: string; label: string };
