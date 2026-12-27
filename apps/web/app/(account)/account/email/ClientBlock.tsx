import { Section } from "@/components/auth/PageHeader";
import { KeyValues } from "@/components/portal/Bits";
import type { ClientSettings } from "@/lib/email/types";

export function ClientBlock({ c, title }: { c: ClientSettings; title: string }) {
  return (
    <Section title={title} description="Use these in Outlook, Apple Mail, Thunderbird or a phone. The user name is the full mailbox address and the password is the one set for that mailbox.">
      <KeyValues items={[
        ["User name", <span key="u" className="type-mono-sm">{c.username}</span>],
        ["Incoming (IMAP)", <span key="i" className="type-mono-sm">{c.imap.host} · port {c.imap.port} · {c.imap.security}</span>],
        ["Incoming (POP3)", <span key="p" className="type-mono-sm">{c.pop3.host} · port {c.pop3.port} · {c.pop3.security}</span>],
        ["Outgoing (SMTP)", <span key="s" className="type-mono-sm">{c.smtp.host} · port {c.smtp.port} · {c.smtp.security} (or {c.smtp.alternative.port} {c.smtp.alternative.security})</span>],
        ["Authentication", c.smtp.authentication],
        ["Webmail", c.webmail ? <a key="w" href={c.webmail} className="text-primary underline" rel="noreferrer">{c.webmail}</a> : "Not offered"],
      ]} />
      {c.notes.length ? <ul className="type-body-sm mt-3 list-disc pl-5 text-ink-muted">{c.notes.map((n) => <li key={n}>{n}</li>)}</ul> : null}
    </Section>
  );
}
