# Patients' data (Health group)

Clinics and hospitals keep records about people's health. This is what the app
collects, who can see it, what is logged, and how long it is kept. It is written for
the clinic's owner and for whoever reviews the app's handling of health data.

## Who is responsible

The clinic or hospital is responsible for its patients' records: it is the **data
controller**. The app keeps the records for it and uses them only to run that
clinic's account. The Patients screen says so (`x-health.data-notice`), and so does
the patient's link.

Pakistan has no data protection act in force yet. The draft Personal Data Protection
Act treats health data as sensitive personal data, needing explicit consent and
stronger safeguards. The rules below are written to that standard. They are not legal
advice: the site's Terms and Privacy pages say the same, and both should be reviewed by
a lawyer before they are relied on.

## What is collected

- **The patient**: name, MR number, sex, date of birth (or an estimated age), phone,
  and optionally CNIC, known allergies, long-term conditions and a photo.
- **The payer** (a Customer): who pays the bills, and their relation to the patient
  (Self, Father, Employer…). A patient is never a Customer; the payer is.
- **Visits**: vitals, complaint, examination, diagnosis (free text) and a separate
  ICD-10 code, advice and a follow-up date.
- **Prescriptions**: medicines, dose, frequency, timing, days and notes.
- **Lab and radiology**: the test, parameter results with ranges and flags, a note,
  and an attached report from an outside lab.
- **Hospital**: admissions (reason, bed stays, charges), the discharge summary, and
  operation theatre bookings.
- **Panel and insurance claims**: the payer, member number, amount and which
  documents were sent. The claim itself goes to the insurer outside the app.
- Bills, payments and advances, as for any customer.

## How it is protected

- **Encrypted in the database** and hidden from serialisation: CNIC (looked up by
  a keyed hash, never stored plain), allergies and conditions; a visit's complaint,
  examination, diagnosis and advice; a prescription's notes; lab results and notes;
  an admission's reason and every discharge summary field. Vitals, medicine names and
  the ICD-10 code are kept plain so they can be searched and reported on.
- **Files** (patient photos, lab attachments) are on the private disk
  (`storage/app/private/patients/{shop}` and `health/{shop}`), served only to
  signed-in staff who may see that patient, with no caching, and never on the public
  disk.
- **Two-step sign-in.** Everyone who can open clinical records must also enter a
  code from an authenticator app (with recovery codes). The owner can reset someone's
  in Health Setup › Privacy.
- **A shorter session.** A clinical user is signed out after 15 minutes without use
  (`EndIdleClinicalSession`).
- **Signed records can't be changed quietly.** Once a doctor signs a visit,
  prescription, lab report or discharge summary, its clinical fields are locked
  (`GuardsSignedRecord`). A correction is an **amendment**: the old value, the new
  one, the reason, who and when, kept beside the original and shown with it. A signed
  prescription's medicines can't be amended at all; the doctor writes a new one.

## Who can see it

- **Front desk** (the Front Desk permission): registering patients, the OPD board
  and tokens, bills, beds, theatre bookings and claims. Not visit notes, diagnoses,
  prescriptions or results.
- **Clinical staff** (the Clinical Records permission): the records. A role marked
  "Only their own patients" (for doctors) sees only patients the doctor has seen, has
  booked, is attending in hospital or is operating on (`App\Support\PatientScope`). A
  doctor with no patients sees none, never everything.
- **The owner.** A clinic's owner is usually its doctor, so a Clinic's owner sees
  the records unless they turn it off. A hospital's owner is management, so a
  Hospital's owner doesn't unless they turn it on. Either way the switch is in Health
  Setup › Privacy, and every change to it is logged.
- **The patient.** The payer's link (`/k/…`) shows bills and payments to whoever
  holds it, as for any customer. Bill lines at a clinic say only "Bill", never a test
  or a medicine. A patient's own prescriptions and lab reports appear only after a
  one-time code sent to **the patient's own phone** (`App\Support\PatientAccess`,
  15 minutes): an adult's code never goes to the payer, so a relative who pays can't
  open an adult's records. A minor's code goes to the guardian (the payer). An adult
  with no phone of their own asks the clinic. A visit marked "don't make available
  online" shows nothing of itself on the link, tests included.

## What is logged (the access log)

Every view, print, change, amendment, share and online opening of a clinical record
is written to the access log (`App\Models\AccessLog`, through `App\Support\AuditTrail`):
who, what, which patient, when and from which address. A download from the patient's
link is logged as "Patient (own link)". The log is append-only: nothing in the app
updates or deletes a line. The owner sees one patient's log from the patient's page
(Access log), and every change to who may see records in Health Setup › Privacy.

## Messages

A patient gets two kinds of WhatsApp message, and only if the clinic has Customer
Messages on and hasn't switched patient messages off:

- an appointment reminder: the clinic and the time, not the doctor;
- "a new record is ready", with the link: not the test or the result.

Never a diagnosis, medicine, test or result in any message. A patient's account is
left out of broadcasts, review requests, back-in-stock alerts and every other
marketing message, whatever the shop (`Broadcasts::recipients`). Meta ads target place,
age and gender only, never a list of people.

## How long it is kept (retention)

- Patient records are **kept indefinitely and never deleted automatically**. Medical
  records are often needed years later (a returning patient, a complaint, a claim),
  and the app doesn't decide when a clinic no longer needs them.
- There is no erase button. A **purge only happens on request, with legal sign-off**:
  the clinic (or the patient, through the clinic) asks, the clinic confirms in writing
  that it has no legal reason to keep the records (an open claim or dispute, a legal
  hold), and the purge is carried out by support and recorded.
- **Adults' own rights.** An adult patient, not their payer or family, decides about
  their own records: they may ask the clinic for a copy (the printed prescription,
  report and discharge summary), to correct something (an amendment beside the
  original, never an overwrite), and to have them purged as above. A minor's guardian
  acts for them until they turn 18; from then on it is the patient's own request.
- Deleting the whole shop deletes everything, photos and lab files included
  (`DeleteShop`). The access log goes with it.
