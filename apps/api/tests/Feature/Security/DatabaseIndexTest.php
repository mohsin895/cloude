<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

// PostgreSQL does not index foreign keys. A new foreign key without an index makes joins and parent deletes scan the child table.
// This fails until the author adds an index or consciously accepts the exemption rules below.
it('has an index that starts with every foreign-key column, except reviewed low-value cases', function () {
    $lookup = ['currency', 'country', 'country_code', 'default_currency', 'quote_currency', 'cycle'];
    $actors = ['created_by', 'updated_by', 'reviewed_by', 'approved_by', 'verified_by', 'decided_by', 'handled_by', 'resolved_by', 'acknowledged_by',
        'entered_by', 'requested_by', 'started_by', 'invited_by', 'accepted_by', 'uploaded_by', 'held_by', 'initiated_by', 'submitted_by', 'quoted_by',
        'author_id', 'assigned_to', 'account_manager_id', 'opened_by', 'placed_by', 'from_staff_id', 'to_staff_id', 'staff_user_id'];
    $smallLinkTables = ['permission_role', 'staff_role', 'plan_locations', 'addon_product', 'provider_account_location', 'support_department_staff'];
    $rows = DB::select(<<<'SQL'
        select c.conrelid::regclass::text as tbl,
               (select string_agg(a.attname, ',' order by k.ord) from unnest(c.conkey) with ordinality k(attnum, ord)
                  join pg_attribute a on a.attrelid = c.conrelid and a.attnum = k.attnum) as cols
        from pg_constraint c
        where c.contype = 'f'
          and not exists (select 1 from pg_index i where i.indrelid = c.conrelid and i.indisvalid
                          and (i.indkey::int2[])[0:array_length(c.conkey, 1) - 1] = c.conkey)
    SQL);
    $missing = [];
    foreach ($rows as $r) {
        if (in_array($r->cols, [...$lookup, ...$actors], true) || in_array($r->tbl, $smallLinkTables, true)) {
            continue;
        }
        $missing[] = "{$r->tbl}({$r->cols})";
    }
    expect($missing)->toBe([]);
});
