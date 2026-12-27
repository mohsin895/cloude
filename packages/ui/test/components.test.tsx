import * as React from "react";
import { render, screen, fireEvent } from "@testing-library/react";
import { Button, Field, Input, Tabs, StatusPill, formatMoney, IconButton, Icon } from "../src";

describe("formatMoney", () => {
  it("uses lakh grouping for BDT", () => {
    expect(formatMoney(150000, "BDT")).toBe("৳1,50,000.00");
    expect(formatMoney(12345678.5, "BDT", { decimals: 0 })).toBe("৳1,23,45,679");
  });
  it("uses western grouping for USD and handles negatives", () => {
    expect(formatMoney(1500, "USD")).toBe("$1,500.00");
    expect(formatMoney(-42.5, "USD", { code: true })).toBe("-USD 42.50");
  });
});

describe("Button", () => {
  it("blocks clicks and announces busy while loading", () => {
    const onClick = vi.fn();
    render(<Button loading onClick={onClick}>Pay invoice</Button>);
    const btn = screen.getByRole("button", { name: /pay invoice/i });
    expect(btn).toHaveProperty("disabled", true);
    expect(btn.getAttribute("aria-busy")).toBe("true");
    fireEvent.click(btn);
    expect(onClick).not.toHaveBeenCalled();
  });
  it("gives icon-only buttons an accessible name", () => {
    render(<IconButton label="Reboot server" icon={<Icon name="reboot" />} />);
    expect(screen.getByRole("button", { name: "Reboot server" })).toBeTruthy();
  });
});

describe("Field", () => {
  it("links label, hint and error to the control", () => {
    render(
      <Field label="Email" error="Enter a valid email." required>
        <Input />
      </Field>
    );
    const input = screen.getByLabelText(/email/i);
    expect(input.getAttribute("aria-invalid")).toBe("true");
    expect(input.hasAttribute("required")).toBe(true);
    const describedBy = input.getAttribute("aria-describedby")!;
    expect(document.getElementById(describedBy)?.textContent).toContain("Enter a valid email.");
  });
});

describe("Tabs", () => {
  it("moves selection with arrow keys (roving tabindex)", () => {
    render(
      <Tabs label="Views" items={[
        { id: "a", label: "Overview", content: "A" },
        { id: "b", label: "Network", content: "B" },
      ]} />
    );
    const [first, second] = screen.getAllByRole("tab");
    expect(first!.getAttribute("aria-selected")).toBe("true");
    fireEvent.keyDown(first!, { key: "ArrowRight" });
    expect(second!.getAttribute("aria-selected")).toBe("true");
    expect(second!.tabIndex).toBe(0);
    expect(screen.getByRole("tabpanel").textContent).toBe("B");
  });
});

describe("StatusPill", () => {
  it("always renders a text label, not colour alone", () => {
    render(<StatusPill status="suspended" />);
    expect(screen.getByText("Suspended")).toBeTruthy();
  });
});
