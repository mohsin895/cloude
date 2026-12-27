import { createHmac, randomBytes } from "node:crypto";
import { readFileSync, existsSync } from "node:fs";
import { expect, type Page } from "@playwright/test";
import { MAIL_LOG } from "./env";

/** Matches a form label exactly, ignoring the required-field asterisk. */
export const L = (text: string) => new RegExp(`^${text.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")}( \\*)?$`);

/** RFC 6238 TOTP (SHA-1, 6 digits, 30 s), as used by authenticator apps. `step` shifts the time window. */
export function totp(secret: string, step = 0): string {
  const alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
  let bits = "";
  for (const c of secret.replace(/=+$/, "").toUpperCase()) bits += alphabet.indexOf(c).toString(2).padStart(5, "0");
  const key = Buffer.from(bits.match(/.{8}/g)!.map((b) => parseInt(b, 2)));
  const counter = Math.floor(Date.now() / 1000 / 30) + step;
  const msg = Buffer.alloc(8);
  msg.writeBigUInt64BE(BigInt(counter));
  const h = createHmac("sha1", key).update(msg).digest();
  const o = h[h.length - 1] & 0xf;
  return (((h.readUInt32BE(o) & 0x7fffffff) % 1_000_000) + "").padStart(6, "0");
}

export function uniqueEmail(prefix: string): string {
  return `${prefix}.${Date.now().toString(36)}${randomBytes(3).toString("hex")}@example.test`;
}

export function randomIp(): string {
  const b = randomBytes(2);
  return `198.18.${b[0]}.${b[1] || 1}`;
}

/** Waits for the newest email to `to` and returns the first link that contains `pathFragment`. */
export async function mailLink(to: string, pathFragment: string, timeoutMs = 10_000): Promise<string> {
  let link: string | undefined;
  await expect.poll(() => {
    if (!existsSync(MAIL_LOG)) return undefined;
    const messages = readFileSync(MAIL_LOG, "utf8") /* Laravel's log mailer writes the plain-text part unencoded */.split(/\[\d{4}-\d{2}-\d{2}[^\]]*\] \w+\.DEBUG: /);
    for (const m of messages.reverse()) {
      if (!new RegExp(`^To: .*${to.replace(/[.+]/g, "\\$&")}`, "mi").test(m)) continue;
      const linkChar = `[^\\s"'<>()\\[\\]]*`;
      const found = m.match(new RegExp(`https?://${linkChar}${pathFragment.replace(/[/?]/g, "\\$&")}${linkChar}`));
      if (found) { link = found[0].replace(/&amp;/g, "&"); return link; }
    }
    return undefined;
  }, { timeout: timeoutMs, message: `email to ${to} containing ${pathFragment}` }).toBeTruthy();
  return link!;
}

export async function register(page: Page, email: string, password = "Str0ng-Passw0rd-1", name = "E2E Customer") {
  await page.goto("/register");
  await page.getByLabel(L("Full name")).fill(name);
  await page.getByLabel(L("Email")).fill(email);
  await page.getByLabel(L("Password")).fill(password);
  await page.getByLabel(/I agree to the Terms/).check();
  await page.getByRole("button", { name: "Create account" }).click();
  await expect(page).toHaveURL(/\/account/);
}

export async function login(page: Page, email: string, password: string, remember = false) {
  await page.goto("/login");
  await page.getByLabel(L("Email")).fill(email);
  await page.getByLabel(L("Password")).fill(password);
  if (remember) await page.getByLabel(/Keep me signed in/).check();
  await page.getByRole("button", { name: "Sign in" }).click();
}

export async function logout(page: Page) {
  await page.getByRole("complementary").getByRole("button", { name: "Sign out" }).click();
  await expect(page).toHaveURL(/\/login\?signed_out=1/);
}
