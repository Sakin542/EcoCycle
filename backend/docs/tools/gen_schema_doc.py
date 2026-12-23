"""Generates the per-table reference for database-architecture.md (repository root)
from the live MySQL schema (information_schema), so the docs match reality.
Usage: python gen_schema_doc.py <output.md>"""
import re
import subprocess
import sys

DB = "ecocycle"
SKIP = {"cache", "cache_locks", "jobs", "job_batches", "failed_jobs", "sessions", "migrations", "password_reset_tokens"}

GROUPS = [
    ("Users and access", ["users", "roles", "permissions", "role_user", "permission_role", "personal_access_tokens"]),
    ("Addresses and waste catalogue", ["addresses", "waste_categories", "waste_items", "waste_reports"]),
    ("Collection", ["collection_requests", "collectors", "vehicles", "collector_vehicle_assignments", "collections", "waste_tracking", "smart_bins", "smart_bin_readings"]),
    ("Recycling, waste bank and rewards", ["recycling_centers", "recycling_transactions", "waste_banks", "waste_bank_transactions", "rewards", "reward_redemptions", "waste_transactions"]),
    ("Communication and community", ["user_notifications", "complaints", "organizations", "organization_users", "cleanup_events", "cleanup_event_participants"]),
    ("Security", ["audit_logs"]),
]


def q(sql, width):
    out = subprocess.run(
        ["docker", "exec", "ecocycle-mysql", "mysql", "-uroot", "-proot123", DB, "-N", "-B", "-e", sql],
        capture_output=True, text=True, encoding="utf-8",
    ).stdout
    rows = [line.split("\t") for line in out.rstrip("\n").splitlines() if line.strip()]
    return [r + [""] * (width - len(r)) for r in rows]  # empty trailing fields


cols = q(f"""SELECT table_name, column_name, column_type, is_nullable, IFNULL(column_default,'∅'), column_key, IFNULL(column_comment,'')
FROM information_schema.columns WHERE table_schema='{DB}' ORDER BY table_name, ordinal_position""", 7)
fks = q(f"""SELECT k.table_name, k.column_name, k.referenced_table_name, r.delete_rule
FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r
ON r.constraint_name=k.constraint_name AND r.constraint_schema=k.table_schema
WHERE k.table_schema='{DB}' AND k.referenced_table_name IS NOT NULL""", 4)
idx = q(f"""SELECT table_name, index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index), MAX(non_unique)
FROM information_schema.statistics WHERE table_schema='{DB}' AND index_name<>'PRIMARY'
GROUP BY table_name, index_name ORDER BY table_name, index_name""", 4)

by_table = {}
for t, c, typ, null, default, key, comment in cols:
    by_table.setdefault(t, []).append((c, typ, null, default, key, comment))
fk_map = {(t, c): (ref, rule) for t, c, ref, rule in fks}
idx_map = {}
for t, name, columns, non_unique in idx:
    idx_map.setdefault(t, []).append((name, columns, non_unique == "0"))

listed = {t for _, ts in GROUPS for t in ts}
missing = sorted(set(by_table) - listed - SKIP)
if missing:
    GROUPS.append(("Other", missing))

lines = ["<!-- Generated from the live schema by gen_schema_doc.py; regenerate after migrations. -->", ""]
for title, tables in GROUPS:
    lines += [f"### {title}", ""]
    for t in tables:
        if t not in by_table:
            continue
        lines += [f"#### `{t}`", "", "| Column | Type | Null | Default | Key / reference |", "| --- | --- | --- | --- | --- |"]
        for c, typ, null, default, key, comment in by_table[t]:
            ref = []
            if key == "PRI":
                ref.append("PK")
            if (t, c) in fk_map:
                r, rule = fk_map[(t, c)]
                ref.append(f"FK → `{r}` (on delete {rule.lower()})")
            if comment:
                ref.append(comment)
            default = "" if default == "∅" else f"`{default}`"
            notes = '; '.join(ref).replace('|', '\\|')  # a bare | would start a new table column
            row = f"| `{c}` | {typ} | {'yes' if null == 'YES' else 'no'} | {default} | {notes} |"
            lines.append(re.sub(r'\|  (?=\|)', '| ', row))  # empty cells as "| |" (markdownlint MD060)
        ix = [f"{'unique ' if u else ''}({cols_})" for name, cols_, u in idx_map.get(t, []) if not name.endswith("_foreign")]
        if ix:
            lines += ["", "Indexes: " + ", ".join(sorted(set(ix)))]
        lines.append("")

open(sys.argv[1], "w", encoding="utf-8", newline="\n").write("\n".join(lines))
print(f"{sum(len(ts) for _, ts in GROUPS)} tables written, {len(fks)} foreign keys")
