"use client";
import * as React from "react";

/* File chooser for tickets. These checks are only a convenience: the API re-checks the extension, the real type,
   the size and the content of every file, and refuses anything it does not accept. */
export const ATTACHMENT_EXTENSIONS = ["png", "jpg", "jpeg", "webp", "pdf", "txt", "log", "csv", "json", "zip"];
export const MAX_BYTES = 10 * 1024 * 1024;
export const MAX_FILES = 5;

export function checkFiles(files: File[]): string | null {
  if (files.length > MAX_FILES) return `Attach at most ${MAX_FILES} files.`;
  for (const f of files) {
    const ext = f.name.split(".").pop()?.toLowerCase() ?? "";
    if (!ATTACHMENT_EXTENSIONS.includes(ext)) return `“${f.name}” is not an allowed file type.`;
    if (f.size > MAX_BYTES) return `“${f.name}” is larger than ${MAX_BYTES / 1024 / 1024} MB.`;
  }
  return null;
}

export function AttachmentPicker({ error, name = "files" }: { error?: string; name?: string }) {
  const [problem, setProblem] = React.useState<string | null>(null);
  const id = React.useId();
  return (
    <div>
      <label htmlFor={id} className="type-label text-ink">Attachments (optional)</label>
      <input id={id} type="file" name={name} multiple accept={ATTACHMENT_EXTENSIONS.map((e) => "." + e).join(",")}
        onChange={(e) => { const msg = checkFiles(Array.from(e.currentTarget.files ?? [])); setProblem(msg); if (msg) e.currentTarget.value = ""; }}
        className="type-body-sm mt-1 block w-full text-ink-muted file:mr-3 file:rounded-md file:border file:border-line file:bg-surface file:px-3 file:py-2 file:text-ink" />
      <p className="type-body-sm mt-1 text-ink-subtle">Up to {MAX_FILES} files, 10 MB each: {ATTACHMENT_EXTENSIONS.join(", ")}. Every file is checked before staff can open it; executables and scripts are always refused.</p>
      {problem || error ? <p role="alert" className="type-body-sm text-danger">{problem ?? error}</p> : null}
    </div>
  );
}
