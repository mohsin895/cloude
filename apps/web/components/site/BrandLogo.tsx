import { Logo } from "@nelsis/ui";

/* The official NELSIS CLOUD lockup (supplied by Nelsis), as transparent light and dark images cut from the original artwork. */
const IMAGE = { light: "/brand/nelsis-logo.png", dark: "/brand/nelsis-logo-dark.png", width: 900, height: 273, alt: "NELSIS CLOUD" } as const;
const MARK = { light: "/brand/nelsis-mark.png", dark: "/brand/nelsis-mark-dark.png", alt: "NELSIS CLOUD" } as const;

export function BrandLogo({ size = "sm", variant = "lockup", className }: { size?: "sm" | "md" | "lg"; variant?: "lockup" | "mark"; className?: string }) {
  return variant === "mark" ? <Logo mark={MARK} variant="mark" size={size} className={className} /> : <Logo image={IMAGE} size={size} className={className} />;
}
