# Students' data (Education group)

Schools, colleges and academies keep records about children. This is what the app
collects, who can see it, and how long it is kept.

## Who is responsible

The school is responsible for its students' records: it is the **data controller**.
The app keeps the records for the school and uses them only to run that school's
account. The Students screen says so (`x-education.data-notice`), and so does the
parent's link.

Pakistan has no data protection act in force yet. The draft Personal Data Protection
Act (2025, building on the 2023 draft) asks for parental consent for children's data
and forbids tracking, profiling or targeted advertising aimed at children. The rules
below are written to that standard.

The app has no Terms of Service or Privacy Policy page (checked 2026-11-28). When one
is written, it should carry the controller statement above. That is the owner's and a
lawyer's decision; the app does not invent legal text.

## What is collected

- The student: name, class and section, roll number, admission number and date,
  status (studying or left), and optionally boy/girl, date of birth and a photo.
- The family (a Customer): the parent's name, mobile and relation.
- Fees (fee vouchers, payments) and daily attendance.
- P2: exam marks and results; the transport route and pickup stop; the **home
  address** (for the van pickup and, if the school chooses, the ID card); certificates
  issued (with what they said when issued); for a fingerprint, the device number (PIN)
  and the guardian's consent (who agreed, when, recorded by which staff member).

Deliberately **not** collected: B-Form or CNIC numbers (not on certificates either),
medical notes, blood group, and fingerprint templates (see below). There are no fields
for them.

## Who can see it

- **Staff.** Screen access is by role (Students & Classes, Student Attendance, Fees).
  A role marked "Only their own classes" (teachers) sees only the sections its staff
  record teaches (`App\Support\ClassScope`). A teacher with no section sees none.
- **Home address** is encrypted in the database (`Student::$casts`, `encrypted`) and
  hidden from serialisation. It shows on the student's own page, the transport riders
  list (staff only) and, only if the school chooses (`shops.id_card_show_address`, or
  per student), the printed ID card. Never on the parent's link or in a message.
- **ID card**: photo, name, class, admission number, school phone and a QR for the
  gate (`StudentCheckIns`). The parent's phone and the address only by the school's
  choice: the card is physical and handed out by the school, so it helps return a
  lost child without being forwardable. Erasing the student stops the QR working.
- **Fingerprints.** A child goes on the fingerprint device only after a parent's or
  guardian's consent is recorded (`StudentCheckIns::consent`). The fingerprint itself
  is enrolled on the device and stays there: templates of students' PINs are never
  kept by the app, even on devices set to keep members' templates
  (`BiometricDevices::keepTemplates`). Withdrawing consent, leaving or erasure takes
  the child off every device. A punch only ever marks Present or Late, never Absent.
- **Marks and results** follow the same scope: a teacher limited to their own classes
  enters marks only for the subjects they teach there (`ClassScope::subjectIdsFor`).
  Parents see results and the report card only behind the same one-time code as
  attendance.
- **Photos** are on the private disk (`storage/app/private/students/{shop}`), served
  only to signed-in staff who may see that student (route `students.photo`), never
  cached. Never on the public disk.
- **Parents.** The family's link (`/k/…`) shows fees and payments to whoever holds it,
  as for any customer. Fee lines carry only the fee and month, never a child's name.
  Children's names and attendance appear only after a one-time code sent to the
  family's phone on file (`App\Support\ParentAccess`, 30 minutes, the app's own code
  rate limits). A forwarded link alone can't open them. The same goes for exam results
  and report cards (`customer-ledger.report-card`). The WhatsApp result message carries
  the marks and position (the family's own child) and the link, nothing more.
- **Marketing.** A student is never a Customer, so customer broadcasts, reminders and
  marketing never reach a child. Meta ads target place, age (18+) and gender only,
  never a list of people.

## How long it is kept (retention)

- A student who **leaves** stays on record: the fee bills they were on are part of the
  school's accounts. Their **photo is deleted** when they are marked as left.
- Once left, the school can **erase** the student's personal details
  (`Students::erase`): the name becomes "Former student ADM-…", date of birth, gender,
  roll number and reason are cleared, and their attendance is deleted. Fee bills stay
  whole, since they never carried the name. P2 adds to erasure: the home address,
  transport stop and route, card choices, the fingerprint consent and the card's QR
  are cleared, marks are deleted, and the child is taken off the devices.
  Certificates already issued keep what they said, as the school's record of them.
- A student who leaves also leaves their batches and comes off the fingerprint
  device.
- Nothing is erased automatically. We suggest erasing after the school's own retention
  period (for example once fees are settled and the school no longer needs a leaving
  certificate).
- Deleting the whole shop deletes everything, photos included (`DeleteShop`).
