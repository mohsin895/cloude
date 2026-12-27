import { clsx, type ClassValue } from "clsx";
import { extendTailwindMerge } from "tailwind-merge";

// Teach tailwind-merge the NELSIS shadow/radius names so overrides resolve correctly.
const twMerge = extendTailwindMerge<"elevation">({
  extend: {
    classGroups: {
      elevation: [{ elevation: ["xs", "sm", "md", "lg", "glow", "none"] }],
      "font-family": [{ font: ["display", "sans", "mono"] }],
    },
  },
});

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs));
}
