"use client";
import { Button } from "@nelsis/ui";

export function PrintButton() {
  return <Button variant="secondary" onClick={() => window.print()} className="print:hidden">Print or save as PDF</Button>;
}
