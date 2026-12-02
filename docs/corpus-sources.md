# Corpus sources

**Owner: M2 (Data & Backend Core).** Describes where every row in [`database/corpus.csv`](../database/corpus.csv) comes from. Sources accessed 30 Nov 2026.

## How the corpus was built

The build plan asked for 60 labelled messages collected from the team's phones. We built the corpus from **scams publicly reported in Ghana** instead, so that it covers more scam types than five phones would. Members can still add real messages they receive (see "Adding a message" below).

- **60 messages:** 30 `scam`, 30 `legit`, across 31 categories.
- **Every row cites a source** in `source_url`: an official alert (Cyber Security Authority, Bank of Ghana, MTN, Telecel), a Ghanaian news report, a fraud guide, or a Ghanaian research paper.
- **`source_type`** says how close a row is to what was reported:
  - `adapted`: follows a message quoted at the source, reworded, with the same key phrases and structure.
  - `reconstructed`: built from a scam the source *describes* (who it claims to be, what it asks for, link or code, deadline) when no full message is quoted.
  - `composite`: a **legitimate** message in the genuine format the source describes. Ghanaian operators don't publish their SMS templates, so these are close approximations, not copies.
- **Privacy:** real people's names and phone numbers are replaced with `[NAME]` and `[NUMBER]`. Official short codes (`*170#`, `*110#`, `*226#`, `100`, `292`) are kept, because the rules need them.
- **Links are invented** in the shapes the reports describe (`.top`, `.xyz`, `.click` domains, `bit.ly`). They are plain text. **Do not visit them.**

## The tune / test split

The `split` column divides the corpus into 40 `tune` rows (20 scam, 20 legit) and 20 `test` rows (10 scam, 10 legit).

- **M3 tunes rules using `tune` rows only.** He doesn't read the `test` rows.
- **The precision and recall in the README come from the `test` rows.** A rule written to match a message will always "catch" that message, so measuring on messages the rules were tuned on would overstate accuracy.

## False-positive candidates

8 legitimate rows are marked `FP candidate` in `notes`. They are genuine messages that sound like scams:
- OTP messages that say "never share this code"
- an operator warning that describes the mistaken-transfer scam
- a genuine "offer expires today" promo
- a "congratulations" bonus-data message
- a SIM re-registration reminder that mentions barring
- a bank outage notice

M5's test plan needs at least 5 of these (FP01 to FP05).

## Sources

| Key | Source | Date | Used for |
|---|---|---|---|
| CSA parcel | [Cyber Security Authority: Fake Parcel Delivery and Clearance Scam](https://csa.gov.gh/cert-gh-alert43.php) | 30 Dec 2025 | Parcel and customs-fee scams; genuine delivery notices |
| CSA investment | [Cyber Security Authority: Investment Scams on the Rise](https://csa.gov.gh/cert-gh-alert33.php) | 17 Sep 2024 | Guaranteed-return investment scams |
| CSA traffic | [GhanaWeb: CSA warns against SMS impersonating TraffiTech-GH](https://www.ghanaweb.com/GhanaHomePage/business/CSA-warns-against-fraudulent-SMS-messages-impersonating-TraffiTech-GH-2060616) | 9 Nov 2026 | Fake traffic-fine texts |
| CSA data | [MyJoyOnline: CSA warns as fake data bundle deals drain wallets](https://www.myjoyonline.com/be-cautious-csa-warns-as-fake-data-bundle-deals-drain-ghanaian-wallets/) | 1 Aug 2025 | Fake data-bundle offers; genuine bundle messages |
| CSA WhatsApp | [GNA: Never share verification codes, Cybersecurity advises](https://gna.org.gh/2024/05/never-share-verification-codes-treat-like-password-cybersecurity-advises/) | May 2024 | WhatsApp code theft; genuine code messages |
| BoG advisory | [GhanaWeb: 20 key takeaways from BoG's advisory on digital fraud](https://www.ghanaweb.com/GhanaHomePage/business/Here-are-20-key-takeaways-from-BoG-s-advisory-on-digital-fraud-and-financial-security-2055618) | Oct 2026 | PIN/OTP requests; genuine bank alerts and OTPs |
| BoG outage | [Pulse Ghana: Bank of Ghana cuts mobile money limits after cyber attacks](https://www.pulse.com.gh/story/bank-of-ghana-mobile-money-transaction-limits-cyber-attacks-2026112909391001441) | 29 Nov 2026 | Fake "bank outage" support; genuine outage notice |
| BoG double | [The Ghana Report: Beware of double-your-money schemes](https://theghanareport.com/news/beware-of-double-your-money-schemes-bog-warns-public/) | Oct 2026 | Investment scams |
| NCA SIM | [NewsGhana: NCA warns against fake SIM blocking message](https://www.newsghana.com.gh/nca-warns-public-against-circulating-fake-sim-blocking-message/) | 2023 | SIM-blocking threats; genuine SIM notices |
| MTN prize | [Graphic Online: SMS fraud, MTN Ghana schools customers](https://www.graphic.com.gh/news/general-news/sms-fraud-mtn-ghana-schools-customers.html) | 2 Mar 2014 | Fake promo winner texts; MTN's official contact rules |
| Telecel | [TechFocus24: Telecel warns against mobile money reversal scams](https://techfocus24.com/telecel-warns-customers-against-mobile-money-reversal-scams/) | 17 Nov 2026 | Genuine Telecel warning and app codes |
| ECG | [MyJoyOnline: ECG warns against fake meter sales, MoMo fraud](https://www.myjoyonline.com/ecg-warns-customers-against-fake-meter-sales-momo-fraud/) | Oct 2026 | Fake meter officers; ECG's genuine payment channels |
| Wrong number | [JBKlutse: Wrong Number MoMo Scam Ghana](https://www.jbklutse.com/wrong-number-momo-scam/) | 5 Jun 2026 | "Sent by mistake" messages |
| Reversal | [TrustCheck: The MoMo reversal scam and how real reversals work](https://trustcheckapp.com/blog/momo-sent-money-by-mistake-reversal-scam) | 15 Oct 2026 | "Sent by mistake" messages; fake credit alerts |
| Top scams | [JBKlutse: Top MoMo Scams in Ghana (2026)](https://www.jbklutse.com/momo-scams-ghana-2026-cybersec/) | 2 Jun 2026 | Fake customer care, wallet-blocked links, prizes, jobs; official short codes |
| Fake agent | [JBKlutse: Fake MoMo Agent Scams](https://www.jbklutse.com/spot-fake-momo-agent/) | 26 May 2026 | Fake agents, "dial this code" tricks |
| Jobs | [JobHubGH: Job scam red flags in Ghana](https://jobhubgh.com/blog/job-scam-red-flags-how-to-spot-a-fake-listing-in-ghana) | 2026 | Job registration-fee scams |
| KYC | [Educative News Room: Scam alert updates in Ghana](https://educativenewsroom.com/scam-alert-updates-in-ghana/) | 2026 | Ghana Card / KYC link scams |
| Research | [Salifu & Nantogmah, *Machine Learning-Based Detection of Mobile Money Scam Messages in Ghana*, arXiv 2610.40544](https://arxiv.org/abs/2610.40544) | 29 Oct 2026 | Categories (loan, family emergency, KYC, fake agent) and genuine message types |

## Limitations to state honestly

- **No row is a verbatim copy of a real SMS.** The scam rows follow reported wording and patterns, and the legitimate rows follow described formats. Accuracy on real messages may differ, so the README should say so.
- **60 messages is small.** One message is worth 5 percentage points on the test split. The numbers show the direction, not a precise rate.
- **Real legitimate messages would help most.** Anyone on the team can replace a `composite` legit row with a real message from their own phone, as long as names, numbers, balances and account numbers are replaced.

## Adding a message

Add a row with the same columns: label, text, category, `source_type`, `source_url`, `reported_date`, split and notes.

- For a message from your own phone, use `source_type = member` and leave `source_url` empty.
- Put new rows in `tune` unless M5 says the test split needs more.
- Run `php tests/corpus_harness.php` before committing.
