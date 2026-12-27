"use client";
import { Checkbox } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { savePreferencesAction, whatsappAction } from "../notification-actions";

export type PrefData = {
  groups: { key: string; label: string }[];
  matrix: Record<string, Record<string, { enabled: boolean; locked: boolean }>>;
  channels: { key: string; available: boolean; reason: string | null }[];
  sms: { verified_phone: boolean };
  whatsapp: { status: string; phone_last4: string | null };
};
const CHANNEL_LABEL: Record<string, string> = { email: "Email", in_app: "In-app", sms: "SMS", push: "Push", whatsapp: "WhatsApp" };
const REASON: Record<string, string> = { sms_not_configured: "not set up on this platform yet", push_not_configured: "not set up on this platform yet", whatsapp_not_configured: "not set up on this platform yet" };

export function PreferencesForm({ data }: { data: PrefData }) {
  const [state, action] = useAction(savePreferencesAction);
  const channels = data.channels;
  return (
    <form action={action} className="flex flex-col gap-4" data-testid="prefs-form">
      <div className="overflow-x-auto rounded-xl border border-line bg-surface">
        <table className="w-full text-left">
          <caption className="sr-only">Which messages reach you on which channel</caption>
          <thead><tr className="border-b border-line"><th scope="col" className="type-label px-4 py-3 text-ink">Message type</th>{channels.map((c) => <th key={c.key} scope="col" className="type-label px-3 py-3 text-center text-ink">{CHANNEL_LABEL[c.key]}{!c.available ? <span className="type-body-sm block font-normal text-ink-subtle">{REASON[c.reason ?? ""] ?? "unavailable"}</span> : null}</th>)}</tr></thead>
          <tbody>
            {data.groups.map((g) => (
              <tr key={g.key} className="border-b border-line last:border-0">
                <th scope="row" className="type-body-md px-4 py-3 font-normal text-ink">{g.label}</th>
                {channels.map((c) => {
                  const cell = data.matrix[g.key]?.[c.key];
                  return (
                    <td key={c.key} className="px-3 py-3 text-center">
                      {cell ? (
                        <>
                          <input type="hidden" name="cell" value={`${g.key}|${c.key}`} />
                          {cell.locked ? <input type="hidden" name={`on:${g.key}|${c.key}`} value="1" /> : null}
                          <Checkbox name={cell.locked ? undefined : `on:${g.key}|${c.key}`} value="1" defaultChecked={cell.enabled} disabled={cell.locked || !c.available} label={<span className="sr-only">{`${g.label} by ${CHANNEL_LABEL[c.key]}${cell.locked ? " (required)" : ""}`}</span>} />
                          {cell.locked ? <span className="type-body-sm block text-ink-subtle">required</span> : null}
                        </>
                      ) : <span className="text-ink-subtle" aria-label="Not used">–</span>}
                    </td>
                  );
                })}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <p className="type-body-sm text-ink-muted">Security and billing messages stay on by email and in-app so you never miss an alert. A channel that is greyed out is not configured on this platform, so nothing is sent on it.</p>
      <FormAlert state={state} />
      <div><SubmitButton>Save preferences</SubmitButton></div>
    </form>
  );
}

export function WhatsappCard({ data, available }: { data: PrefData["whatsapp"] & { verified: boolean }; available: boolean }) {
  const [state, action] = useAction(whatsappAction);
  const on = data.status === "confirmed";
  return (
    <form action={action} className="flex flex-col gap-3">
      <p className="type-body-md text-ink">{on ? `WhatsApp messages go to your verified number ending ${data.phone_last4}.` : "Get important alerts on WhatsApp. We only message the phone number you already verified, and only after you agree here."}</p>
      {!available ? <p className="type-body-sm text-ink-muted">WhatsApp is not set up on this platform yet, so nothing would be sent.</p> : null}
      {!on && !data.verified ? <p className="type-body-sm text-ink-muted">Verify a phone number in your profile first.</p> : null}
      {!on && available && data.verified ? <Checkbox name="consent" value="1" label="I agree to receive WhatsApp messages about my account on my verified number. I can turn this off at any time." required /> : null}
      <input type="hidden" name="intent" value={on ? "optout" : "optin"} />
      <FormAlert state={state} />
      {on || (available && data.verified) ? <div><SubmitButton>{on ? "Turn off WhatsApp" : "Turn on WhatsApp"}</SubmitButton></div> : null}
    </form>
  );
}
