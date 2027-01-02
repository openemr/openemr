# EHI Import

The EHI exporter module can also import data in the format it exports: a directory
of `<table>.csv` files, each with a header row of OpenEMR column names. Rows are
written through OpenEMR's services, not raw SQL, so ids, UUIDs, validation and
audit logging work as they do for the standard API.

Import is separate from export. It has its own code (`src/Import/`), tables and
commands, and it changes nothing about how export works.

This first version imports `insurance_companies`. The simple patient template reader
converts one-row-per-patient CSV files into `patient_data` source rows; the actual
patient writer remains a separate table importer.

## Turn it on

Enable the module as usual (**Modules > Manage Modules**, *Electronic Health
Information Exporter*). Installing it creates the import tables beside the export
tables: `ehi_import_batch` (one row per run), `ehi_import_source_map` (which OpenEMR
record each source row became) and `ehi_import_switch` (whether import is on).

Import is off by default, even while export is in use. Turn it on for a limited
time, 7 days by default and at most 30:

```bash
bin/console ehi:import-enable --user=admin --days=7
bin/console ehi:import-disable --user=admin
```

After its end date import turns itself off. Turning it on, its end date, turning
it off, every import batch and every rollback are written to the audit log
(event `ehi-import`).

## Import

```bash
bin/console ehi:import ehi-csv /path/to/export --source-system=old-clinic --user=admin --preview
bin/console ehi:import ehi-csv /path/to/export --source-system=old-clinic --user=admin --dry-run
bin/console ehi:import ehi-csv /path/to/export --source-system=old-clinic --user=admin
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
bin/console ehi:rollback <batch-id> --user=admin
```

Deletes the records the batch created, newest first, in one transaction. Records
it only linked to are left alone. It refuses if anything still refers to a created
record, such as a policy that points at an imported insurance company.

## Simple patient template

A practice that has patient records in a spreadsheet but no EHR can use the
single-file template at `samples/simple-patient-template.csv`. Copy it, keep
one patient per row, and replace the example with the practice's data. The
included example is synthetic.

The reader maps the friendly template headings to the EHI `patient_data` columns:

| Template column | EHI column |
|---|---|
| `source_id` | `pid` (source identifier for re-runs; not the destination patient id) |
| `first_name` | `fname` |
| `middle_name` | `mname` |
| `last_name` | `lname` |
| `date_of_birth` | `DOB` |
| `sex` | `sex` |
| `street`, `city`, `state`, `postal_code`, `country_code` | same-named `patient_data` columns |
| `phone` | `phone_cell` |
| `email`, `language`, `race`, `ethnicity`, `preferred_name` | same-named `patient_data` columns |

Required headings are `source_id`, `first_name`, `last_name`, `date_of_birth`
and `sex`. All other columns are optional. `source_id` must be unique within the
file and stable between runs; it is used only to identify source rows. OpenEMR's
PatientService assigns the destination `pid`, `pubpid` and UUID.

Unknown or duplicate headings are rejected instead of being silently discarded.
The template uses the same delimiter, enclosure and encoding options as EHI CSV
imports. `date_of_birth` should use `YYYY-MM-DD`.

Preview a template with:

```bash
bin/console ehi:import simple-csv /path/to/patients.csv --source-system=clinic-spreadsheet --user=admin --preview
```

The reader outputs ordinary `patient_data` rows for the shared import pipeline.
Running the import also requires a `patient_data` table importer to be registered;
that writer is intentionally separate from this template-reader task.
