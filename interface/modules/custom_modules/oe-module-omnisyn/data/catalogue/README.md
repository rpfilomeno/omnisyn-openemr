# Code list data

Data files for the demo seed (`OMNISYN_SEED_DEMO=1`). Synthetic demo data only: nothing here is clinical, billing or
fee guidance.

## Provenance

- Source: the SQL dump `OmniSyn_OpenEMR_Codes.sql` from the OmniSyn demo project, SHA-256
  `a1da5b7a30a0e2701bd01496b2a31cac84924bb319450df0cf35121afbac67e7` (recorded in `manifest.json`). The dump itself is
  not committed.
- Fees in `fee_overlay.json`: the workbook `OmniSyn_Master_Data_v12.xlsx`, SHA-256
  `80d351dd0351cb426ecb9fc83f19be114b09b1ac0179f9a839234ec36d37f11f`. The workbook itself is not committed.
- TOSP procedure codes and descriptions: the public MOH TOSP 2026 schedule (updated 1 Jun 2026), as in the OmniSyn
  repository's `tosp_procedures.csv`.
- The five `OSD-*` demo procedure codes, the 23 `OS-*` service codes and every fee are invented for the demo. They are
  not MOH or insurer figures.
- ICD-10 descriptions are the standard short and long titles.
- No CPT descriptors are included; the CPT4 code type slot is only named.
- The TOSP list comes from public Ministry of Health information, shipped with the module as reference data.

## Files

| File | Holds |
|---|---|
| `tosp.json` | 2,120 procedure codes for the CPT4 type (code, text, short text `TOSP <band>`, fee or null, superbill category), sorted by code |
| `services.json` | 23 outpatient service codes for the HCPCS type, same fields |
| `icd10.json` | 50 diagnoses for `icd10_dx_order_code` (dx_code, formatted code, short and long text) |
| `superbill.json` | the two fee-sheet categories `omn_tosp` and `omn_svc` (id, title, sequence) |
| `fee_overlay.json` | fees (and category) for the nine seeded TOSP codes the dump leaves without a fee; not dump output, not counted in `manifest.json`, applied only where the code has no fee and no standard price |
| `manifest.json` | source file name and SHA-256, row counts per file, and the list of TOSP bands found in `tosp.json` |

The bands in `manifest.json` are the only list of bands the module accepts when it sends a procedure code as its band
(see `docs/MAPPING.md`).

## Regenerate

```
php scripts/build_catalogue.php <path to the dump> <output directory>
```

The same dump gives byte-identical files, so the output can be compared with this directory. The converter reads the
dump's tuples only and never runs any SQL. It refuses a dump with anything it cannot reproduce exactly. It is a
developer tool and is not run at provisioning.
