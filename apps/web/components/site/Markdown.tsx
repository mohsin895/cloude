import Link from "next/link";
import ReactMarkdown from "react-markdown";
import remarkGfm from "remark-gfm";

/* CMS Markdown renderer. react-markdown does not render raw HTML, so CMS content cannot inject
   scripts. Internal links use next/link; external links open safely. */
export function Markdown({ children, className }: { children: string; className?: string }) {
  return (
    <div className={`nc-prose ${className ?? ""}`}>
      <ReactMarkdown
        remarkPlugins={[remarkGfm]}
        components={{
          a: ({ href = "", children }) =>
            href.startsWith("/") ? (
              <Link href={href}>{children}</Link>
            ) : (
              <a href={href} target="_blank" rel="noopener noreferrer">{children}</a>
            ),
          table: ({ children }) => (
            <div className="my-5 overflow-x-auto rounded-lg border border-line"><table>{children}</table></div>
          ),
        }}
      >
        {children}
      </ReactMarkdown>
    </div>
  );
}
