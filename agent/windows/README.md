# HisabOKitab print agent (Windows)

Food group P2. This is a small Windows program that prints kitchen tickets and bills to thermal printers. It needs no browser window.

## How it works

- The agent runs on one of the shop's computers and calls **out** to the server every 3 seconds:
  - `POST /print-agent/v1/claim` returns the jobs waiting for that shop.
  - `POST /print-agent/v1/jobs/{id}/result` reports how each job went.
- It signs in with a bearer token (`hpa_…`) made on **Food Setup → Printers**. The token is shown once and only its hash is stored.
- Nothing calls the agent, so no port is opened on the shop's network.
- Each job is the ESC/POS bytes for one printer, made on the server (`App\Printing\TicketRenderer`). The agent sends them as they are:
  - **Network printer:** raw TCP to `IP:port` (port 9100 on most thermal printers).
  - **USB printer installed in Windows:** through the Windows spooler as RAW data, using the printer's name exactly as Windows shows it.
- Failures:
  - A job the agent doesn't report on within 60 seconds goes back in the queue.
  - After 3 failed tries it stops, and the Printers screen offers Retry.
  - Browser printing (P1) always keeps working.
- Not supported in P2: Android tablets and Bluetooth printers.

## Build

The agent is written in C# 5 for .NET Framework 4.x, which is built into Windows 10 and 11. Nothing else needs installing to run it or to build it.

```powershell
powershell -ExecutionPolicy Bypass -File build.ps1                                   # dist\HisabPrintAgent.exe
powershell -ExecutionPolicy Bypass -File build.ps1 -Sign -Thumbprint <thumbprint>    # build and sign
```

## Install at the shop

Run this as administrator on the computer the printers are connected to:

```
HisabPrintAgent setup https://app.hisabokitab.com hpa_xxxxxxxx
HisabPrintAgent install       # a Windows service that starts with Windows and restarts if it stops
HisabPrintAgent console       # or run it in a window to watch what it prints
HisabPrintAgent uninstall
```

- Settings and the log are kept in `C:\ProgramData\HisabPrintAgent\`.
- The download link shown on the Printers screen comes from `PRINT_AGENT_DOWNLOAD_URL`. Host the **signed** exe there, and not in `public/`.

## Code signing (the owner's purchase)

An unsigned exe triggers a Windows SmartScreen "Windows protected your PC" warning when it is downloaded. Signing removes the "unknown publisher" warning.

**What to buy:** an **OV (Organization Validation) code-signing certificate** issued to the business, for example from Sectigo, DigiCert, SSL.com or GlobalSign. Budget roughly US$200–500 a year.

- Since June 2023, every code-signing certificate's private key must live on a hardware token (USB) or in the CA's cloud signing service. The CA ships the token, or opens a cloud signing account.
- The CA validates the business. It will ask for the company registration documents, a phone number it can verify, and an address.
- An **EV** certificate builds SmartScreen trust immediately, but it costs more and has stricter checks. An OV certificate builds trust as downloads accumulate.
- Microsoft's Trusted Signing (Azure Artifact Signing) is cheaper, but check that it accepts a business in Pakistan before choosing it.

**What to hand over once it's bought:** either one of these.

- **Option A:** the USB token and its PIN, on the build machine for signing. Install the CA's token driver and the Windows SDK's signtool.
- **Option B (better):** you sign it yourself. Run `build.ps1 -Sign` on your own PC with the token plugged in, then upload the signed exe.

Whichever you choose, also send:

- the certificate's **thumbprint**, or the exact name it is issued to;
- the **timestamp URL** your CA recommends (the default is Sectigo's).
