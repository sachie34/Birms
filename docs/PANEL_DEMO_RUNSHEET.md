# BIRMS — Panel Demonstration Run Sheet

**Use this with:** [Panel Demo Status](PANEL_DEMO_STATUS.md) and the [MSIT XAMPP Acceptance Runbook](MSIT_XAMPP_ACCEPTANCE_RUNBOOK.md)  
**Candidate build:** latest `cleanup` branch head in [draft PR #50](https://github.com/sachie34/Birms/pull/50); application/test commit `d89f55a` passed all 8 PHP/MariaDB CI matrix jobs ([run 47129901179](https://github.com/sachie34/Birms/actions/runs/47129901179)).  
**Suggested duration:** 7–8 minutes  
**Data rule:** Use only fictitious DEMO ONLY records. Never show real resident information.

> This is a candidate-branch demonstration guide. PR #50 is not merged; do not describe this candidate as the current `main` release.

## Before the panel enters

- [ ] Start Apache and MySQL in XAMPP; open the BIRMS sign-in page.
- [ ] Confirm the database is `barangay_db_work` or another isolated `_test` database. Never use `barangay_db`.
- [ ] Prepare separate browser profiles for Staff, Secretary, Chairman and Admin. Keep the resident kiosk in a separate browser/device if you plan to show it.
- [ ] Confirm the demo data is present: six DEMO-RES residents, three certificate templates, four document request states, three official blotter cases, three resident blotter intake states, one future hearing/summons example, two venues/reservations and three service-queue tickets.
- [ ] Keep the four role accounts ready. The seeders create no accounts or passwords.
- [ ] Optionally open the public queue display and confirm it shows ticket numbers only.
- [ ] Do not rely on email OTP: seeded email addresses end in `.invalid`. This build has no SMS sending.
- [ ] Use the on-screen kiosk URL unless a real phone/LAN QR scan has already passed on the actual network.

## Live sequence — Staff → Secretary → Chairman → Admin

Use pre-seeded records so you can demonstrate each role without needing to create new data during the presentation.

| Time | Role / screen | Manual actions | What to explain |
|---|---|---|---|
| 0:00–0:30 | Opening | Open the BIRMS sign-in page and introduce the system | “BIRMS organizes resident records and the Documents, Blotter and Venue services with role-based access.” |
| 0:30–2:30 | **1. Staff** | Open Document Requests. Open the pre-seeded READY request `DEMO-DOC-READY-01`; confirm requirements are complete; approve only if it is still awaiting the final decision. Open its saved certificate draft/PDF preview and point out the DRAFT — NOT ISSUED marking. If already released, use the issuance-history record instead. Then show one pending resident blotter intake, a venue reservation, and Service Queue. Call the next number aloud and mark it Served or Skipped only if using a prepared demo ticket. | “Staff handles final operational processing: final document decisions, certificate release/printing, blotter intake review, venue reservation decisions and queue calls.” |
| 2:30–4:15 | **2. Secretary** | Open a separate Secretary session. Open a different pending document request and review its requirements; do not make the final approve/reject decision. Show the certificate-template wording, DEMO ONLY summons wording, and the venue/room availability toggle. | “The Secretary checks requirements, maintains approved document and summons wording, and controls room availability. The Secretary does not issue certificates, make final document decisions, approve reservations or manage queues.” |
| 4:15–5:15 | **3. Chairman / Captain** | Open the Chairman session. Show read-only resident/request/issuance-history views and reports. Do not edit or submit operational forms. | “The Chairman has oversight access and remains read-only. The stored signature is applied by the system where configured; the Chairman does not perform operational issuance.” |
| 5:15–6:45 | **4. Admin** | Open the Admin session. Show user/role administration, system settings, reference data, audit history and backup page. Do not run restore or change live settings during the panel. | “Admin manages the technical configuration and accounts. Administrative access is separate from daily service processing.” |
| 6:45–7:30 | Closing | Return to the dashboard or show the public queue display and issuance history | “Automated CI has passed. Local XAMPP, phone/LAN, email delivery, printer and restore checks are separate and are only passed after testing on the target equipment.” |

### Optional resident kiosk preview

If time permits, open the shared kiosk QR on a separate browser/device. Use a synthetic Resident ID and the birthdate shown on that resident's profile. Show the service choices and explain that a resident receives a reference number and queue ticket. Do not depend on email OTP or a real phone scan unless those have already passed local acceptance.

## Recommended seeded examples

- **Kiosk identity:** use DEMO-RES-0001 through DEMO-RES-0006. Read the date of birth from the matching seeded resident profile; do not assume one universal birthdate.
- **Document request states:** `DEMO-DOC-PENDING-01`, `DEMO-DOC-READY-01`, `DEMO-DOC-REJECT-01`, and `DEMO-DOC-ISSUED-01`.
- **Saved draft:** `DEMO-DOC-READY-01` has a saved unissued draft for Staff review.
- **Resident blotter intake:** `MSIT-DEMO-BLT-PND-01` (Pending), an Accepted submission linked to `MSIT-DEMO-BLT-0001`, and `MSIT-DEMO-BLT-REJ-01` (Rejected).
- **Hearing/summons:** one future hearing is linked to an open demo case; the Secretary can edit the DEMO ONLY summons wording and preview the prepared sample.
- **Sample venue reservations:** `DEMO-VEN-0001` and `DEMO-VEN-0002`.
- **Demo templates:** Barangay Clearance, Certificate of Residency and Certificate of Indigency. Each is labelled DEMO ONLY — NOT AN OFFICIAL DOCUMENT, has a zero demonstration fee, and does not use a fabricated Chairman signature.

## Recovery plan if something goes wrong

1. **A sample request has already been processed:** choose another seeded request with the required state. Do not reseed a partially modified dataset.
2. **Kiosk identity does not work:** use another seeded Resident ID and copy the birthdate from that resident's profile. Do not use the `.invalid` email OTP path.
3. **The phone QR does not load:** use the kiosk URL on the server PC and explain that phone/LAN access is a separate network acceptance item.
4. **PDF preview or printer has trouble:** show the protected browser preview only if it renders correctly. Do not claim the physical printer is verified.
5. **A role action is unavailable:** confirm the active account and role. Do not borrow an administrator session to make an operational action look successful.
6. **A page errors:** capture the URL and visible error, return to the prepared dashboard, and continue with another verified sample. Do not edit the live database during the panel.

## Claims to avoid

- Do not say SMS is supported; this candidate is email-only.
- Do not say a DEMO ONLY PDF is an official barangay certificate.
- Do not say the target XAMPP PC, phone, kiosk hardware or printer has been tested unless that test was actually performed.
- Do not claim online payments, a COMELEC API integration or scheduled automatic backups.
- Do not call the system production-ready based on CI alone.

## After the demonstration

Preserve the database and screenshots/logs used as evidence. Keep demo records isolated from real barangay data. Before real deployment, complete the full role, network, email, backup/restore, performance, print-layout and policy sign-off tests in the acceptance and production runbooks.
