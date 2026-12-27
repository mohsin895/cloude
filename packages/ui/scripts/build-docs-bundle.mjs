// Builds the documentation site's bundle: components/bundle.js (window.NelsisUI, React from window),
// components/bundle.css (compiled Tailwind) and components/index.d.ts.
import { build } from "esbuild";
import { execSync } from "node:child_process";
import { readFileSync, writeFileSync, mkdirSync, readdirSync } from "node:fs";
import { resolve, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const out = resolve(root, "design-system/project/components");
mkdirSync(out, { recursive: true });

const globals = {
  name: "window-react",
  setup(b) {
    b.onResolve({ filter: /^react(-dom)?(\/.*)?$/ }, (a) => ({ path: a.path, namespace: "g" }));
    b.onLoad({ filter: /.*/, namespace: "g" }, (a) => {
      if (a.path === "react") return { contents: "module.exports = window.React;", loader: "js" };
      if (a.path === "react-dom" || a.path === "react-dom/client") return { contents: "module.exports = window.ReactDOM;", loader: "js" };
      if (a.path === "react/jsx-runtime" || a.path === "react/jsx-dev-runtime")
        return {
          contents: `var R = window.React; exports.Fragment = R.Fragment;
exports.jsx = exports.jsxs = exports.jsxDEV = function (t, p, k) { return R.createElement(t, k === undefined ? p : Object.assign({}, p, { key: k })); };`,
          loader: "js",
        };
      throw new Error("unexpected react import " + a.path);
    });
  },
};

const res = await build({
  entryPoints: [resolve(root, "design-system/src/entry.ts")],
  bundle: true,
  format: "iife",
  globalName: "__NelsisUI",
  platform: "browser",
  target: "es2020",
  jsx: "automatic",
  minify: true,
  write: false,
  legalComments: "none",
  define: { "process.env.NODE_ENV": '"production"' },
  plugins: [globals],
});
let js = res.outputFiles[0].text;
const ns = "NelsisUI";
const names = [
  "Button", "IconButton", "Field", "Input", "Textarea", "Select", "Checkbox", "Switch", "Badge", "StatusPill", "Card",
  "DataTable", "Tabs", "Breadcrumbs", "Sidebar", "TopNav", "Pagination", "Modal", "Drawer", "Alert", "ToastProvider",
  "Tooltip", "Spinner", "Skeleton", "Progress", "StatCard", "UsageMeter", "ResourceCard", "EmptyState", "Avatar",
  "Logo", "Icon", "Reveal",
];
js = js.replace(/<\/script/gi, "<\\/script").replace(/<!--/g, "\\x3C!--");
const header = `/* @ds-bundle: ${JSON.stringify({ format: 4, namespace: ns, components: names.map((name) => ({ name })) })} */\n`;
js = header + js + `\nwindow.${ns} = __NelsisUI;\n`;
if (/<\/script|<!--/i.test(js)) throw new Error("bundle still contains a forbidden sequence");
writeFileSync(resolve(out, "bundle.js"), js);
console.log("bundle.js", (js.length / 1024).toFixed(0), "KB");

execSync(`npx @tailwindcss/cli -i design-system/src/docs.css -o design-system/project/components/bundle.css --minify`, { cwd: root, stdio: "inherit" });
const css = readFileSync(resolve(out, "bundle.css"), "utf8");
if (/<\/style/i.test(css)) throw new Error("bundle.css contains </style");
console.log("bundle.css", (css.length / 1024).toFixed(0), "KB");

execSync(`npx dts-bundle-generator --no-check --project design-system/tsconfig.dts.json --export-referenced-types=false -o design-system/project/components/index.d.ts design-system/src/entry.ts`, { cwd: root, stdio: "inherit" });
console.log("previews:", readdirSync(out).filter((d) => !d.includes(".")).length);
