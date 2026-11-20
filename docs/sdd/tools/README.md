# Diagram generators

These scripts produce the diagrams in `../diagrams/` from one model per diagram, so the draw.io file, the standard BPMN file, and the PNG preview never disagree. Edit the model in the script, then regenerate. Do not hand-edit a generated file and then regenerate over it.

Requirements: Python 3 with `matplotlib`. For BPMN checks: Node.js and `npx bpmnlint` (recommended rules).

| Script | Produces | Command (from this folder) |
|---|---|---|
| `build_bpmn.py` (uses `bpmn_engine.py`) | `DG-06-bpmn-fee-setup-and-billing.drawio` (3 pages), `DG-06.1/.2/.3-*.bpmn` | `python3 build_bpmn.py` (writes to `../diagrams/`; prints a layout check) |
| `bpmn_preview.py` | `DG-06.1/.2/.3-*-preview.png` | `python3 bpmn_preview.py` |
| `build_dg01.py` | DG-01 system context | `python3 build_dg01.py <out.drawio> <preview.png>` |
| `build_dg04.py` | DG-04 use cases | `python3 build_dg04.py <out.drawio> <preview.png>` |
| `build_dg06.py` | DG-06 Fee Setup → Billing swimlane overview | `python3 build_dg06.py <out.drawio> <preview.png>` |
| `pack_drawio.py` | Compresses a `.drawio` file in place and writes an app.diagrams.net link | `python3 pack_drawio.py <file.drawio> <link.txt>` |

Checks after regenerating BPMN:

```
npx bpmnlint ../diagrams/DG-06.1-bpmn-fee-setup.bpmn
npx bpmnlint ../diagrams/DG-06.2-bpmn-student-billing.bpmn
npx bpmnlint ../diagrams/DG-06.3-bpmn-billing-during-term.bpmn
```

The `.bpmnlintrc` used: `{ "extends": "bpmnlint:recommended" }`.
