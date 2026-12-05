# SafeCedi Band Thresholds (Phase 2 — Tune Split Justification)

**Owner:** M3 (Signature Feature Engineer)
**Engine version:** `0.2.0-phase2` (`21` language/action rules in `engine/rules.php` + `13` link heuristics in `engine/link_rules.php`)
**Evaluated on:** `database/corpus.csv` with `--split=tune` only (`n = 40`: `20` scam, `20` legitimate). The `test` split (`n = 20`) was **not** inspected.

---

## 1. Score Distribution on `split=tune`

Measured directly with `Engine::evaluate()` (`0..100` capped score):

| Class | Count | Min | Median | Max | Observed scores |
|---|---:|---:|---:|---:|---|
| Legitimate (`legit`) | 20 | 0 | 0 | 15 | `0` (×14), `5` (×5), `15` (×1) |
| Scam (`scam`) | 20 | 40 | 63 | 100 | `40, 45 (×5), 48, 55 (×2), 60, 63, 65 (×2), 68, 75, 80, 84, 85, 100 (×2)` |

Key observations from the `tune` rows:
- **19 of 20 legitimate messages score `0` or `5`.** The five `5`-point messages are normal balance/payment notices containing an official USSD code like `*170#`, `*110#`, `*138#`, or `*226#` (`LANG_DIAL_CODE` = `5`).
- **The highest legitimate score is `15`** (the legitimate Ghana Card SIM-registration reminder: *"SIMs not linked to a Ghana Card will be barred… Do not share your PIN"*). Its `LANG_PIN_REQUEST` match was suppressed by the sentence-local `exclude` guard (`Do not share`), leaving only `LANG_ACCOUNT_UPDATE` (`15`).
- **The lowest scam score is `40`** (fake prize SMS with `LANG_URGENCY` `15` + `LANG_PRIZE` `25`), followed by `45–55` for mistaken-transfer, family-emergency, traffic-fine, and delivery scams.
- **Scams combining a threat/credential ask with a phishing link score `60–100`** (e.g. `momo-restore-gh.xyz/login` and `mtn-bundle-deal.click` hit `100`).

---

## 2. Chosen Band Cut-offs (`score_band()`)

| Score range | Band | `band_slug` | Tune `legit` | Tune `scam` | Why this cut-off |
|---|---|---|---:|---:|---|
| `0 – 14` | **Looks Safe** | `looks_safe` | 19 | 0 | Allows routine telco/bank messages and harmless USSD codes (`LANG_DIAL_CODE` = `5`) without warning fatigue. |
| `15 – 29` | **Unclear** | `unclear` | 1 | 0 | Holds single medium/weak clues (e.g. `LANG_ACCOUNT_UPDATE` = `15`, `LANG_URGENCY` = `15`, or a bare shortener `LINK_SHORTENER` = `14` before Phase 3 redirect resolution) so we never claim "Looks Safe" or cry wolf. |
| `30 – 59` | **Suspicious** | `suspicious` | 0 | 9 | Sits in the clean `16..39` gap between the highest legit row (`15`) and lowest scam row (`40`). Requires at least two corroborating clues (or one high-weight credential ask like `LANG_PIN_REQUEST` = `35`). Matches `tests/corpus_harness.php`'s flagged threshold (`>= 30`). |
| `60 – 100` | **Dangerous** | `dangerous` | 0 | 11 | Requires multiple high-risk signals together (e.g. SIM block `25` + PIN request `35` = `60`, or lookalike `30` + risky TLD `18` + urgency `15` = `63`). **Constraint satisfied: zero legitimate tune rows reach Dangerous (or even Suspicious).** |

---

## 3. Honest Caveats for the Viva

1. **Sample size is small (`n = 40` tune rows).** Twenty messages per class is enough to verify that routine `*170#` messages stay below `15` and multi-signal scams clear `30`/`60`, **not** enough to give tight statistical confidence intervals around exact boundaries like `28` vs `32` or `58` vs `62`.
2. **Do not quote `tune` 100% / 100% as accuracy.** The rules and weights were authored while looking at the `tune` split; unseen generalisation is measured once at the end on the sealed `test` split (`n = 20`) via `tests/corpus_harness.php` / `tests/corpus_report.php --split=test`.
3. **Unclear is a real outcome.** In Phase 3, an unreachable URL (`REP_UNREACHABLE` = `5`) or single-signal message stays in `Unclear`/`Suspicious` rather than defaulting to `Looks Safe`.
