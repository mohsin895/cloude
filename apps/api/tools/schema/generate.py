#!/usr/bin/env python3
"""
Scaffolding generator: spec.py → app/Modules/<Module>/Database/Migrations/*.php + Models/*.php

Run ONCE for the initial schema (Phase 03). Afterwards edit the generated files by hand and add new
migrations for every change; re-running this would overwrite reviewed code. It refuses to overwrite
existing migrations unless --force is given.
"""
import os
import re
import sys

sys.path.insert(0, os.path.dirname(__file__))
from spec import M  # noqa: E402

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
FORCE = "--force" in sys.argv
DATE = "2026_12_19"

# table -> (module, model)
REGISTRY = {}
for mod, d in M.items():
    for t in d["tables"]:
        REGISTRY[t["table"]] = (mod, t["model"])
# core / reference tables live in app/Core (hand-written migrations)
CORE_TABLES = {"currencies": "Currency", "countries": "Country"}


def studly(s):
    return "".join(p[:1].upper() + p[1:] for p in re.split(r"[_\-]", s) if p)


def camel(s):
    st = studly(s)
    return st[:1].lower() + st[1:]


def plural(word):
    if word.endswith("y") and not word.endswith(("ay", "ey", "oy", "uy")):
        return word[:-1] + "ies"
    if word.endswith(("s", "x", "ch", "sh")):
        return word + "es"
    return word + "s"


def parse(col):
    parts = col.split(":")
    name, typ = parts[0], parts[1]
    rest = parts[2:]
    c = {"name": name, "type": typ, "arg": None, "null": False, "unique": False, "index": False, "default": None,
         "on_delete": "restrict", "cur": "currency", "signed": False, "inverse": None}
    if typ in ("str", "dec", "enum", "fk") and rest and not re.match(r"^(null|unique|index|default=|restrict|cascade|setnull|cur=|signed|inverse=)", rest[0]):
        c["arg"] = rest.pop(0)
    for m in rest:
        if m == "null":
            c["null"] = True
        elif m == "unique":
            c["unique"] = True
        elif m == "index":
            c["index"] = True
        elif m.startswith("default="):
            c["default"] = m.split("=", 1)[1]
        elif m in ("restrict", "cascade", "setnull"):
            c["on_delete"] = m
        elif m.startswith("cur="):
            c["cur"] = m.split("=", 1)[1]
        elif m == "signed":
            c["signed"] = True
        elif m.startswith("inverse="):
            c["inverse"] = m.split("=", 1)[1]
    return c


def php_default(c):
    d = c["default"]
    if d is None:
        return ""
    if c["type"] == "bool":
        return f"->default({'true' if d == 'true' else 'false'})"
    if c["type"] in ("int", "bigint", "smallint", "money", "dec"):
        return f"->default({d})" if c["type"] not in ("money", "dec") else f"->default('{d}')"
    return f"->default('{d}')"


def column_php(t, c, raws):
    n, typ, arg = c["name"], c["type"], c["arg"]
    tb = t["table"]
    line = None
    if typ == "str":
        line = f"$table->string('{n}', {arg or 255})"
    elif typ == "text":
        line = f"$table->text('{n}')"
    elif typ in ("secret", "secretjson"):
        line = f"$table->text('{n}')"
    elif typ == "password":
        line = f"$table->string('{n}')"
    elif typ == "int":
        line = f"$table->integer('{n}')"
    elif typ == "bigint":
        line = f"$table->bigInteger('{n}')"
    elif typ == "smallint":
        line = f"$table->smallInteger('{n}')"
    elif typ == "bool":
        line = f"$table->boolean('{n}')"
    elif typ == "json":
        line = f"$table->jsonb('{n}')"
    elif typ == "date":
        line = f"$table->date('{n}')"
    elif typ == "ts":
        line = f"$table->timestampTz('{n}')"
    elif typ == "ip":
        line = f"$table->ipAddress('{n}')"
    elif typ == "cidr":
        line = f"$table->string('{n}', 43)"
        raws.append(f'ALTER TABLE {tb} ALTER COLUMN "{n}" TYPE cidr USING "{n}"::cidr')
    elif typ == "citext":
        line = f"$table->string('{n}', 320)"
        raws.append(f'ALTER TABLE {tb} ALTER COLUMN "{n}" TYPE citext')
    elif typ == "dec":
        p, s = arg.split(",")
        line = f"$table->decimal('{n}', {p}, {s})"
    elif typ == "money":
        line = f"$table->money('{n}')"  # Blueprint macro: DECIMAL(19,4)
        if not c["signed"]:
            raws.append(f'ALTER TABLE {tb} ADD CONSTRAINT {tb}_{n}_non_negative CHECK ("{n}" >= 0)')
    elif typ == "currency":
        line = f"$table->currencyCode('{n}')"  # macro: CHAR(3) + FK currencies.code
    elif typ == "country":
        line = f"$table->countryCode('{n}')"  # macro: CHAR(2) + FK countries.code
    elif typ == "enum":
        vals = ", ".join(f"'{v}'" for v in arg.split(","))
        line = f"$table->enum('{n}', [{vals}])"
    elif typ == "fk":
        target = arg
        od = {"restrict": "restrictOnDelete()", "cascade": "cascadeOnDelete()", "setnull": "nullOnDelete()"}[c["on_delete"]]
        nul = "->nullable()" if c["null"] else ""
        uq = "->unique()" if c["unique"] else ""
        return f"$table->foreignUlid('{n}'){nul}{uq}->constrained('{target}')->{od};"
    elif typ == "morph":
        return f"$table->{'nullableUlidMorphs' if c['null'] else 'ulidMorphs'}('{n}');"
    else:
        raise ValueError(f"unknown type {typ} in {tb}.{n}")
    if c["null"]:
        line += "->nullable()"
    line += php_default(c)
    if c["unique"]:
        line += "->unique()"
    if c["index"]:
        line += "->index()"
    return line + ";"


def migration(mod, tables):
    first = min(t["order"] for t in tables)
    fname = f"{DATE}_{first:06d}_create_{re.sub(r'(?<!^)(?=[A-Z])', '_', mod).lower()}_tables.php"
    ups, downs = [], []
    for t in sorted(tables, key=lambda x: x["order"]):
        raws = list(t["raw"])
        cols = [parse(c) for c in t["cols"]]
        body = []
        if t["pk"] == "ulid":
            body.append("$table->ulid('id')->primary();")
        for c in cols:
            body.append(column_php(t, c, raws))
        uniques = list(t["uniques"])
        if t["pk"] == "none":  # pure pivot: composite primary key, no surrogate id, no model
            body.append(f"$table->primary([{', '.join(repr(x) for x in uniques.pop(0))}]);".replace('"', "'"))
        for u in uniques:
            body.append(f"$table->unique([{', '.join(repr(x) for x in u)}]);".replace('"', "'"))
        for ix in t["indexes"]:
            body.append(f"$table->index([{', '.join(repr(x) for x in ix)}]);".replace('"', "'"))
        if t["timestamps"]:
            body.append("$table->timestampsTz();")
        for i, chk in enumerate(t["checks"]):
            raws.append(f"ALTER TABLE {t['table']} ADD CONSTRAINT {t['table']}_check_{i + 1} CHECK ({chk})")
        if t["append_only"]:
            raws.append(f"SELECT nelsis_make_append_only('{t['table']}')")
        comment = f"        // {t['model'] if t['pk'] != 'none' else 'pivot'}" + (" · append-only (UPDATE/DELETE blocked by trigger)" if t["append_only"] else "")
        up = [comment, f"        Schema::create('{t['table']}', function (Blueprint $table) {{"]
        up += [f"            {b}" for b in body]
        up.append("        });")
        for r in raws:
            r_php = r.replace("'", "\\'")
            up.append(f"        DB::statement('{r_php}');")
        ups.append("\n".join(up))
        downs.insert(0, f"        Schema::dropIfExists('{t['table']}');")
    extra_up = EXTRA_UP.get(mod, "")
    extra_down = EXTRA_DOWN.get(mod, "")
    php = f"""<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

/*
 * {mod} module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{{
    public function up(): void
    {{
{chr(10).join(chr(10).join([u, '']) for u in ups).rstrip()}
{extra_up}    }}

    public function down(): void
    {{
{extra_down}{chr(10).join(downs)}
    }}
}};
"""
    return fname, php


def model(mod, t, children):
    cols = [parse(c) for c in t["cols"]]
    cls = t["model"]
    is_auth = cls in ("User", "StaffUser")
    uses = {"App\\Core\\Database\\Model"} if not is_auth else {"App\\Core\\Database\\AuthModel"}
    traits = []
    if t["audit"]:
        uses.add("App\\Core\\Audit\\Auditable")
        traits.append("Auditable")
    if t["append_only"]:
        uses.add("App\\Core\\Database\\Concerns\\AppendOnly")
        traits.append("AppendOnly")
    casts, fillable, props, rels = {}, [], [], []
    for c in cols:
        n, typ = c["name"], c["type"]
        if typ == "morph":
            fillable += [f"{n}_type", f"{n}_id"]
            props.append(f" * @property string|null ${n}_type")
            props.append(f" * @property string|null ${n}_id")
            rels.append(f"""    /** @return MorphTo<Model, $this> */
    public function {camel(n)}(): MorphTo
    {{
        return $this->morphTo();
    }}""")
            uses.add("Illuminate\\Database\\Eloquent\\Relations\\MorphTo")
            uses.add("Illuminate\\Database\\Eloquent\\Model as EloquentModel") if False else None
            continue
        fillable.append(n)
        phptype = "string"
        if typ in ("bool",):
            casts[n] = "'boolean'"; phptype = "bool"
        elif typ in ("int", "bigint", "smallint"):
            casts[n] = "'integer'"; phptype = "int"
        elif typ == "json":
            casts[n] = "'array'"; phptype = "array<array-key, mixed>"
        elif typ == "ts":
            casts[n] = "'immutable_datetime'"; phptype = "\\Carbon\\CarbonImmutable"
        elif typ == "date":
            casts[n] = "'immutable_date'"; phptype = "\\Carbon\\CarbonImmutable"
        elif typ == "secret":
            casts[n] = "'encrypted'"
        elif typ == "secretjson":
            casts[n] = "'encrypted:array'"; phptype = "array<array-key, mixed>"
        elif typ == "password":
            casts[n] = "'hashed'"
        elif typ == "money":
            casts[n] = f"MoneyCast::class.':{c['cur']}'"; phptype = "\\Brick\\Money\\Money"
            uses.add("App\\Core\\Support\\Money\\MoneyCast")
        elif typ == "dec":
            casts[n] = f"'decimal:{c['arg'].split(',')[1]}'"
        elif typ == "fk":
            target = c["arg"]
            tmod, tmodel = REGISTRY.get(target, ("Core", CORE_TABLES.get(target)))
            fqcn = f"App\\Modules\\{tmod}\\Models\\{tmodel}" if tmod != "Core" else f"App\\Core\\Reference\\{tmodel}"
            if tmodel != cls:
                uses.add(fqcn)
            rel = camel(n[:-3] if n.endswith("_id") else n)
            rels.append(f"""    /** @return BelongsTo<{tmodel}, $this> */
    public function {rel}(): BelongsTo
    {{
        return $this->belongsTo({tmodel}::class, '{n}');
    }}""")
            uses.add("Illuminate\\Database\\Eloquent\\Relations\\BelongsTo")
        if typ in ("currency",):
            rels.append(f"""    /** @return BelongsTo<Currency, $this> */
    public function {camel(n) if n != 'currency' else 'currencyModel'}(): BelongsTo
    {{
        return $this->belongsTo(Currency::class, '{n}', 'code');
    }}""") if n == "currency" else None
            if n == "currency":
                uses.add("App\\Core\\Reference\\Currency")
                uses.add("Illuminate\\Database\\Eloquent\\Relations\\BelongsTo")
        nullable = "|null" if c["null"] else ""
        props.append(f" * @property {phptype}{nullable} ${n}")
    for (child_mod, child_model, fkcol, inverse, one) in children:
        if child_model != cls:
            uses.add(f"App\\Modules\\{child_mod}\\Models\\{child_model}")
        kind = "HasOne" if one else "HasMany"
        uses.add(f"Illuminate\\Database\\Eloquent\\Relations\\{kind}")
        rels.append(f"""    /** @return {kind}<{child_model}, $this> */
    public function {inverse}(): {kind}
    {{
        return $this->{'hasOne' if one else 'hasMany'}({child_model}::class, '{fkcol}');
    }}""")
    extra = EXTRA_METHODS.get(cls, "")
    for u in EXTRA_USES.get(cls, []):
        uses.add(u)
    for tr in EXTRA_TRAITS.get(cls, []):
        traits.append(tr)
    base = "AuthModel" if is_auth else "Model"
    implements = " implements MustVerifyEmail" if cls == "User" else ""
    if cls == "User":
        uses.add("Illuminate\\Contracts\\Auth\\MustVerifyEmail")
    uses.discard(None)
    own_ns = f"App\\Modules\\{mod}\\Models\\"
    use_lines = "\n".join(f"use {u};" for u in sorted(u for u in uses if u and not (u.startswith(own_ns) and "\\" not in u[len(own_ns):])))
    trait_line = f"    use {', '.join(traits)};\n\n" if traits else ""
    hidden = f"\n    /** @var list<string> */\n    protected $hidden = [{', '.join(repr(h) for h in t['hidden'])}];\n".replace('"', "'") if t["hidden"] else ""
    ts = "" if t["timestamps"] else "\n    public $timestamps = false;\n"
    casts_php = "\n".join(f"            '{k}' => {v}," for k, v in casts.items())
    fill = ", ".join(f"'{f}'" for f in fillable)
    props_php = "\n".join(props)
    rels_php = "\n\n".join(r for r in rels if r)
    return f"""<?php

declare(strict_types=1);

namespace App\\Modules\\{mod}\\Models;

{use_lines}

/**
 * Table `{t['table']}`.
 *
 * @property string $id
{props_php}
 */
class {cls} extends {base}{implements}
{{
{trait_line}    protected $table = '{t['table']}';
{ts}
    /** @var list<string> */
    protected $fillable = [{fill}];
{hidden}
    protected function casts(): array
    {{
        return [
{casts_php}
        ];
    }}
{('' if not rels_php else chr(10) + rels_php + chr(10))}{extra}}}
"""


# ── hand-written additions merged into generated files ──
EXTRA_TRAITS = {
    "User": ["HasApiTokens", "Notifiable"],
    "StaffUser": ["HasApiTokens", "Notifiable"],
}
EXTRA_USES = {
    "User": ["Laravel\\Sanctum\\HasApiTokens", "Illuminate\\Notifications\\Notifiable", "App\\Modules\\Companies\\Models\\Organization",
             "Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany", "App\\Modules\\Customers\\Models\\CustomerProfile",
             "Illuminate\\Database\\Eloquent\\Relations\\HasOne"],
    "StaffUser": ["Laravel\\Sanctum\\HasApiTokens", "Illuminate\\Notifications\\Notifiable",
                  "Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany"],
    "Role": ["Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany"],
}
EXTRA_METHODS = {
    "User": """
    /** @return BelongsToMany<Organization, $this> */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_members')->withPivot('role_id')->withTimestamps();
    }

    /** @return HasOne<CustomerProfile, $this> */
    public function profile(): HasOne
    {
        return $this->hasOne(CustomerProfile::class);
    }

    public function hasMfaEnabled(): bool
    {
        return $this->mfa_enabled_at !== null && $this->mfa_secret !== null;
    }
""",
    "StaffUser": """
    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'staff_role')->withTimestamps();
    }

    public function hasMfaEnabled(): bool
    {
        return $this->mfa_enabled_at !== null && $this->mfa_secret !== null;
    }

    /** Permission check across all assigned roles; memoised per model instance. */
    public function hasPermission(string $permission): bool
    {
        $this->permissionCache ??= $this->roles()->with('permissions')->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('name'))
            ->unique()->values()->all();

        return in_array($permission, $this->permissionCache, true);
    }

    /** @var list<string>|null */
    private ?array $permissionCache = null;
""",
    "Role": """
    /** @return BelongsToMany<Permission, $this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'permission_role');
    }
""",
}

# Raw SQL beyond plain tables
EXTRA_UP = {
    "Billing": """
        // Double-entry invariant, checked at COMMIT: for every transaction and currency, debits = credits.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION nelsis_ledger_balanced() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE unbalanced record;
            BEGIN
                SELECT ledger_transaction_id, currency, SUM(debit) AS d, SUM(credit) AS c INTO unbalanced
                FROM ledger_entries WHERE ledger_transaction_id = NEW.ledger_transaction_id
                GROUP BY ledger_transaction_id, currency HAVING SUM(debit) <> SUM(credit) LIMIT 1;
                IF FOUND THEN
                    RAISE EXCEPTION 'Ledger transaction % is unbalanced in %: debit % credit %',
                        unbalanced.ledger_transaction_id, unbalanced.currency, unbalanced.d, unbalanced.c
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END $$;
            CREATE CONSTRAINT TRIGGER ledger_entries_balanced
                AFTER INSERT ON ledger_entries DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION nelsis_ledger_balanced();
        SQL);
""",
    "Analytics": """
        // usage_samples: high-volume metering, range-partitioned by month. Partitions for the coming months
        // are created by `php artisan analytics:partitions` (scheduled daily); a DEFAULT partition catches strays.
        DB::unprepared(<<<'SQL'
            CREATE TABLE usage_samples (
                id char(26) NOT NULL,
                service_id char(26) NOT NULL REFERENCES services(id) ON DELETE CASCADE,
                metric varchar(64) NOT NULL,
                value numeric(20,6) NOT NULL,
                sampled_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (id, sampled_at)
            ) PARTITION BY RANGE (sampled_at);
            CREATE INDEX usage_samples_service_metric_idx ON usage_samples (service_id, metric, sampled_at);
            CREATE TABLE usage_samples_default PARTITION OF usage_samples DEFAULT;
        SQL);
""",
}
EXTRA_DOWN = {
    "Billing": "        DB::unprepared('DROP TRIGGER IF EXISTS ledger_entries_balanced ON ledger_entries; DROP FUNCTION IF EXISTS nelsis_ledger_balanced() CASCADE;');\n",
    "Analytics": "        DB::unprepared('DROP TABLE IF EXISTS usage_samples CASCADE;');\n",
}


def main():
    # children map for inverse relations
    children = {}
    for mod, d in M.items():
        for t in d["tables"]:
            for raw in t["cols"]:
                c = parse(raw)
                if c["type"] != "fk":
                    continue
                parent = c["arg"]
                if parent not in REGISTRY:
                    continue
                pmod, _ = REGISTRY[parent]
                if t["pk"] == "none":
                    continue
                if c["inverse"] or pmod == mod:
                    inv = c["inverse"] or camel(plural(t["table"]) if not t["table"].endswith("s") else t["table"])
                    if c["unique"] and not c["inverse"]:
                        inv = camel(t["model"])
                    children.setdefault(parent, []).append((mod, t["model"], c["name"], inv, c["unique"]))
    written = 0
    for mod, d in M.items():
        base = os.path.join(ROOT, "app", "Modules", mod)
        os.makedirs(os.path.join(base, "Database", "Migrations"), exist_ok=True)
        os.makedirs(os.path.join(base, "Models"), exist_ok=True)
        fname, php = migration(mod, d["tables"])
        path = os.path.join(base, "Database", "Migrations", fname)
        if os.path.exists(path) and not FORCE:
            print("skip (exists)", path)
        else:
            open(path, "w").write(php)
            written += 1
        for t in d["tables"]:
            if t["pk"] == "none":
                continue
            mp = os.path.join(base, "Models", t["model"] + ".php")
            if os.path.exists(mp) and not FORCE:
                continue
            open(mp, "w").write(model(mod, t, children.get(t["table"], [])))
            written += 1
    # Morph map: stable aliases (table names) stored in *_type columns instead of class names.
    lines = ["<?php", "", "declare(strict_types=1);", "", "// Generated by tools/schema/generate.py. Aliases are stored in polymorphic *_type columns: never rename one.", "return ["]
    for mod, d in M.items():
        for t in d["tables"]:
            if t["pk"] == "none":
                continue
            lines.append(f"    '{t['table']}' => \\App\\Modules\\{mod}\\Models\\{t['model']}::class,")
    lines += ["    'audit_logs' => \\App\\Core\\Audit\\AuditLog::class,", "    'outbox_events' => \\App\\Core\\Outbox\\OutboxEvent::class,", "];", ""]
    open(os.path.join(ROOT, "app", "Core", "Database", "morph_map.php"), "w").write("\n".join(lines))
    print("files written:", written)


if __name__ == "__main__":
    main()
