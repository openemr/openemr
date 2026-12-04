# OpenEMR EHI Importer

Imports data in the format the EHI exporter writes: a directory of `<table>.csv`
files, each with a header row of OpenEMR column names. Rows are written through
OpenEMR's services, not raw SQL, so ids, UUIDs, validation and audit logging work
as they do for the standard API.

This first version imports `insurance_companies`. Patients, policies, appointments
and a simple one-row-per-patient template come next.

## Enable it

The module ships with OpenEMR and is off by default. In **Modules > Manage Modules**,
register, install and enable *Electronic Health Information Importer*, or from the
command line:

```bash
bin/console openemr:zfc-module --modaction=discover
bin/console openemr:zfc-module --modname=oe-module-ehi-importer --modaction=install
bin/console openemr:zfc-module --modname=oe-module-ehi-importer --modaction=enable
```

Installing creates two tables: `ehi_import_batch` (one row per run) and
`ehi_import_source_map` (which OpenEMR record each source row became).

## Import

```bash
bin/console ehi-importer:import ehi-csv /path/to/export --source-system=old-clinic --user=admin --preview
bin/console ehi-importer:import ehi-csv /path/to/export --source-system=old-clinic --user=admin --dry-run
bin/console ehi-importer:import ehi-csv /path/to/export --source-system=old-clinic --user=admin
```

Every run first prints a plan: which columns are written, ignored or unknown, and
what will happen to each row:

| Action | Meaning |
|---|---|
| insert | A new OpenEMR record will be written |
| link to existing | One existing record already holds this row (for insurance companies: same name, ignoring case, and same payer id) |
| already imported | An earlier batch from the same `--source-system` imported this source id |
| ambiguous | More than one existing record matches |
| invalid | The row has errors, listed with its line number |

- `--preview` stops after the plan.
- `--dry-run` writes every row that isn't ambiguous or invalid, then rolls it all back.
- A real run refuses to start while any row is ambiguous or invalid. Otherwise it
  writes everything in one transaction and prints a batch id.

`--user` must be an active administrator (`admin/super`). For files that didn't come
from the EHI exporter, `--delimiter` (`\t` for tab), `--enclosure` and `--encoding`
(e.g. `Windows-1252`) say how to read them.

Re-running the same files with the same `--source-system` skips rows already imported.

## Undo

```bash
bin/console ehi-importer:rollback <batch-id> --user=admin
```

Deletes the records the batch created, newest first, in one transaction. Records
it only linked to are left alone. It refuses if anything still refers to a created
record, such as a policy that points at an imported insurance company.
