# BIRMS — Revised MSIT Panel Demonstration Guide

**Current demonstration candidate:** `cleanup` branch at the candidate head shown in [draft PR #50](https://github.com/sachie34/Birms/pull/50); this branch is not merged into `main`.  
**Current cleanup candidate:** [Draft PR #50](https://github.com/sachie34/Birms/pull/50). Use the latest branch head shown in the PR; this guide is kept with the candidate branch.  
**Candidate ZIP:** [Download the cleanup branch](https://github.com/sachie34/Birms/archive/refs/heads/cleanup.zip). Do not mistake this draft candidate for a merged main release.  
**Controlling requirements:** `BRMS_SRS_Revised.docx`  
**Defense preparation:** [Timed demo run sheet](PANEL_DEMO_RUNSHEET.md) · [Panel questions and suggested answers](PANEL_DEFENSE_QA.md)

> **Important:** Candidate CI run [47135440560](https://github.com/sachie34/Birms/actions/runs/47135440560) passed all 8 PHP 8.3–8.6 / MariaDB 10.4 and 10.11 matrix jobs for application/test commit `8256c7b9b009ce14994a36f26a7cd6ea4ca8265d`. The completed logs report 52 PASS / 0 FAIL security/authentication checks, 298 PASS / 0 FAIL / 0 NOT TESTED module checks, schema parity across all 30 tables, successful base demo-seed verification, and 16 PASS / 0 FAIL extended demo checks. The target XAMPP PC, phone/LAN QR, physical kiosk, live email, printer and restore remain separate local acceptance items; this is not production approval.

## 1. What the current candidate demonstrates

BIRMS is a browser-based Barangay Information and Records Management System. The current cleanup candidate provides a resident QR/kiosk entry point and separate service workflows for Documents, Blotter and Venue, supported by individual service queues, staff processing, reports, audit history and protected backup/restore.

Resident notifications are **email-only**. Active SMS provider adapters, SMS sending and SMS administration are not available in this build. Historical SMS tables/records remain only for compatibility and audit preservation.

## 2. Current role responsibilities

The interface uses the revised operational role names. Existing database role IDs `captain` and `clerk` are mapped internally to **Chairman** and **Staff** for compatibility with existing accounts.

| Role | What to demonstrate | Actions that must remain unavailable |
|---|---|---|
| **Admin** | Technical administration: user accounts/roles, system settings, reference data, signature image, audit, reports and backup; also has the authorized administrative access needed to support all modules | No ordinary resident-facing activity is required for the Admin demonstration |
| **Chairman / Punong Barangay** | Read-only review of permitted resident, request, issuance-history, blotter, hearing, venue, queue, report and cash-ledger records. The stored Chairman signature is applied automatically to eligible certificates. | Cannot edit operational records, approve/reject requests, manage queues or venues, issue/print certificates as an operational action, or change system settings |
| **Secretary** | View resident records; intake/edit document requests and review requirements; edit certificate templates and hearing-summons wording; maintain permitted blotter/hearing records; change room/venue availability; view/export reports | Cannot make final document decisions, issue certificates, approve venue reservations, manage service queues, or administer accounts/general settings |
| **Staff** | Process document requests and make final approve/reject decisions after requirements are complete; review generated certificate drafts and release eligible certificates; review resident blotter submissions; manage venue reservations and service queues | Cannot administer users/roles, general system settings, or unrestricted audit/backup configuration |
| **Resident** | Use the shared QR/kiosk to request documents, submit/follow up blotter reports, request venues, obtain a queue ticket and track only their own requests | Cannot access staff/admin pages or another resident's private records |

A hidden button is not sufficient protection. For a role-denial demonstration, use a separate account and verify that a direct URL or forged POST is rejected server-side without changing data.

## 3. Resident kiosk and service workflows

### Shared QR and identity

1. The resident scans the shared QR or opens the kiosk. The QR is a shared entry point and must not contain resident personal information.
2. The resident chooses a service, then verifies identity using Resident ID and birthdate.
3. The seeded resident records use reserved `.invalid` email addresses. For the standard seeded demo, use Resident ID (`DEMO-RES-0001` through `DEMO-RES-0006`) and the birthdate shown on that resident's profile. The synthetic email addresses cannot receive OTP messages or resident notices.
4. The name-and-birthdate fallback can send a one-time code to a real resident's registered email address when a mail transport is configured and tested. Use it only with a controlled test mailbox during acceptance; otherwise use Resident ID/birthdate or ask Staff for counter assistance.
5. The kiosk session is short-lived and resets after inactivity. A later resident must not see the previous resident's identity, receipt, ticket or request details.
6. The public queue display must not expose resident-identifying information. Request tracking is restricted to the verified resident's own records.

### Documents and certificates

1. Resident submits a document request and receives a reference number and Documents queue ticket.
2. Secretary checks the requirements and records missing items or marks them Complete only after verification.
3. Staff makes the final approve/reject decision. A rejection requires a reason.
4. Approval creates a saved certificate draft and PDF preview. The draft remains **DRAFT — NOT ISSUED**; it is not an issued barangay certificate.
5. Staff reviews and releases the saved draft. Release creates issuance history and any applicable cash-ledger entry. The saved reference, wording, fee and signature snapshot are retained.
6. The resident checks the request status using the verified resident flow.

### Blotter

A resident submits a blotter/complaint report through the kiosk. Staff reviews the submission; acceptance creates the official blotter case. Permitted staff maintain the case and hearing information through the configured status history. Official blotter records are retained; deletion is not used as a shortcut.

### Venue and hearing-room availability

Residents can request a venue through the kiosk. Staff handles reservation decisions and the system rejects overlapping bookings for the same venue/time. The Secretary can set the venue/room availability used for blotter and hearing arrangements. The Chairman can view but cannot alter the records.

### Service queues

Documents, Blotter and Venue have separate queues. Staff can issue a counter ticket when needed, choose the service, click **Call next**, announce the service and number aloud (for example, “Documents number 3”), then mark it Served, Skipped or Cancelled. The public display is optional for a verbal-call demonstration; it shows only service and ticket number, not resident details. Email, phone QR and physical kiosk hardware are not required for Staff to call numbers aloud.

## 4. Suggested panel demonstration sequence

For a timed rehearsal with role-by-role cues and recovery steps, use the [7–8 minute Panel Demo Run Sheet](PANEL_DEMO_RUNSHEET.md). The requested manual role order is **Staff → Secretary → Chairman → Admin**.

Use separate browser profiles for Admin, Secretary, Staff and Chairman. Use a separate resident browser/device for the kiosk.

1. **Staff:** process the pre-seeded READY document request, inspect its saved draft, show the blotter intake and venue reservation, then demonstrate the queue by calling a prepared ticket aloud. Use an already-approved/ready example so Staff does not skip the Secretary's requirements-review handoff.
2. **Secretary:** review a separate pending request's requirements, maintain certificate wording and DEMO ONLY summons wording, and show the venue/room availability toggle. Do not make final document decisions, issue certificates, approve venue reservations or manage queues.
3. **Chairman / Captain:** show permitted records and reports in read-only mode. Do not edit records or perform operational actions.
4. **Admin:** show user/role administration, system settings, reference data, audit and backup controls. Do not perform a restore or change settings during the panel.
5. **Optional resident preview:** if time permits, use a separate kiosk browser and synthetic resident to show the shared QR entry and service menu. Avoid relying on email OTP or an unverified phone/LAN scan.
6. **Close:** summarize the role handoffs and distinguish hosted automated CI from local XAMPP, network, email, printer and restore checks that still require observed evidence.

## 5. Local XAMPP preparation

Use the detailed [MSIT XAMPP and Role Acceptance Runbook](MSIT_XAMPP_ACCEPTANCE_RUNBOOK.md) for the full install and test procedure.

Before replacing the local project, back up the whole existing folder and export the working database. Extract the `cleanup` candidate ZIP into a clean folder rather than over the older project so removed files cannot remain behind. This is a draft PR candidate, not a merged release. Restore only the necessary private local configuration and storage files from the backup. Confirm the private configuration points to `barangay_db_work` (or a separate `*_test` database), never the original `barangay_db`.

The sample-data seeder creates fictitious DEMO ONLY residents, certificate templates and request states, resident blotter intake states, official demo blotter cases, a Secretary-managed future hearing/summons example, venue reservations and synchronized queue tickets. It does not create users or default passwords. Create the four staff-role accounts separately and use separate browser profiles.

Example local URLs, after a successful XAMPP installation:

- Staff/admin sign-in: `http://localhost/Birms-main/public/index.php`
- Shared resident kiosk: `http://localhost/Birms-main/public/kiosk/index.php`
- Public queue display: `http://localhost/Birms-main/public/queue/display.php`

These localhost URLs work only on the server PC. A phone must use the server's LAN-reachable HTTPS address and must be tested on the actual barangay network.

## 6. Automated verification evidence

The current cleanup application/test commit `d89f55a1784c6547bca5f4fa4ece4be0174118fb` passed GitHub Actions run [47129901179](https://github.com/sachie34/Birms/actions/runs/47129901179) across all eight PHP/MariaDB combinations. This run includes the current source and regression-test changes. Check the latest [cleanup branch Actions](https://github.com/sachie34/Birms/actions?query=branch%3Acleanup) before installing the latest candidate:

- PHP 8.3, 8.4, 8.5 and 8.6;
- MariaDB 10.4 and 10.11;
- **8/8 jobs succeeded**;
- every job reported **52/52 security/authentication/audit checks** and **297/297 module integration checks**;
- every job reported **0 failures** and **0 not-tested checks**;
- PHP syntax/include checks, XAMPP setup preflight, migrations, schema verification, demo dataset creation and repeat-seed idempotency all passed.

The test logs were inspected for each of the eight jobs. This is hosted CI evidence; it does not prove that the target XAMPP PC, phone/LAN QR, physical kiosk, actual email delivery, office printer or restore process has passed.

## 7. Items that must not be claimed as passed without local evidence

The following remain **NOT RUN** until someone performs and records them on the target equipment:

- The installed Windows/XAMPP versions, including the PHP version loaded by both CLI and Apache.
- A real QR scan from a phone connected to the barangay LAN.
- Physical touchscreen/kiosk operation and inactivity reset.
- Actual email delivery to a controlled mailbox.
- Certificate PDF layout and printing on the intended office printer.
- Full-system backup and restore into a separate scratch application/database/storage location.
- Performance with representative data, concurrent staff use, and LAN/power-outage recovery.
- Approval of official certificate/summons wording, layout, fee schedule, signature policy and agency report templates.

The system does not provide SMS sending, online payment processing, a COMELEC API lookup or scheduled backup jobs in this candidate. Do not present those as completed features.

**Acceptance rule:** the system is ready for a panel demonstration only after the candidate is installed on the actual demo PC, the core role and resident journeys are observed there, and the presentation uses synthetic records. Production readiness requires the additional security, policy, network, backup/restore and office sign-off gates in the acceptance and deployment runbooks.
