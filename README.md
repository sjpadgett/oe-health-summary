# My Health Summary

A patient-facing SMART on FHIR app for OpenEMR. A patient opens it from the patient portal, or signs
in on the app's own page, and sees their record in one place:

- **Allergies** first, high-risk ones marked.
- **Health problems**, current and past.
- **Medicines:** prescriptions with dosage, prescriber and refills, plus medicines on their list.
- **Test results**, flagged high or low against the lab's normal range, with a trend line and the
  full history of each test, and lab reports with their conclusions.
- **Vital signs:** blood pressure, weight, heart rate and the rest, with trend lines and every reading.
- **Visits and clinical notes:** notes are shown as text, and other documents can be downloaded.
- **Immunizations, procedures, care team, goals and care plans, insurance, implanted devices,
  smoking status.**
- **Upcoming appointments.**
- **Print or save as PDF:** the whole record, including the detail pages.
- **Download** everything as a FHIR file the patient can keep or share.

It only reads. It never writes to the chart.

## Install in five minutes

You need PHP 8.1+ with curl on a web server with HTTPS, and an OpenEMR with the FHIR API and the
patient portal on. No database, no Composer, no build step, no configuration file to edit.

### Local Docker testing

With Docker Compose installed, start the app from this folder:

```bash
docker compose up --build
```

Open `http://localhost:8080/setup.php`. On an unclaimed fresh install, this first request creates
the setup key; it is not generated when the container starts. The key is stored in the
`healthsummary-state` volume at `/var/lib/healthsummary/setup-key.txt`; read it with:

```bash
docker compose exec app cat /var/lib/healthsummary/setup-key.txt
```

The app source is copied into the image and is not used for writable state. Compose persists state
in the `healthsummary-state` volume through `HEALTHSUMMARY_VAR`. Use `docker compose down` to stop
the app; the volume remains. This HTTP setup is for local development only, not production.

When configuring OpenEMR, use an address reachable **from the container**. For OpenEMR running
directly on the host, use `host.docker.internal` with its port; on Linux, this hostname may need a
host-gateway mapping in Compose. For OpenEMR in another container, connect both services to the same
Docker network and use its service name and container port. The correct address depends on your
OpenEMR topology.

#### SMART against this local OpenEMR: HTTPS proxy

The local Compose setup provides a TLS proxy at `https://openemr.test:9443`, forwarding internally
by HTTP to the OpenEMR service on `development-easy_default`. The proxy does not use or change
OpenEMR's existing self-signed HTTPS endpoint. The app container trusts the mkcert CA for normal
certificate verification; verification is not disabled. A second route,
`https://openemr.test:9444`, forwards to the app's HTTP service on port 8080. Both use the same
trusted certificate and hostname; the app container reaches the routes through the shared Docker
network and the `openemr.test` alias.

Prerequisites (performed separately by the operator):

- `mkcert` is installed and its CA is trusted by the host/browser.
- `openemr.test` resolves to `127.0.0.1` on the host.
- Certificate and key exist at `~/.local/share/oe-health-summary/tls/openemr.test.pem` and
  `openemr.test-key.pem`, respectively; the certificate includes `DNS:openemr.test`.
- OpenEMR is already running on Docker network `development-easy_default`.

From this folder, validate these prerequisites and export the paths for Compose:

```bash
. ./scripts/setup-local-tls.sh
export OE_HEALTHSUMMARY_TLS_DIR="$HOME/.local/share/oe-health-summary/tls"
export MKCERT_CAROOT="$(mkcert -CAROOT)"
docker compose up --build -d app tls-proxy
```

The setup script only checks prerequisites and prints locations; it does not install packages, edit
hosts/trust stores, or create/copy private artifacts. Compose mounts the key and CA read-only from
their existing locations. The TLS proxy shares the external OpenEMR network and adds the
`openemr.test` network alias, so both the browser and app container use the same URL. Keep the
private key outside this repository.

After confirming both proxy routes and TLS trust, use `https://openemr.test:9444` as the **App
address** in My Health Summary setup (this is the public URL of the app's `public/` directory).
The app's registered launch URI must be
`https://openemr.test:9444/launch.php`; its OAuth callback/redirect URI must be
`https://openemr.test:9444/callback.php`. The app address is saved in its persistent config, so
check it before registration. A default first-run detection on an HTTP request such as
`http://localhost:8080/setup.php` would otherwise store an unusable HTTP/localhost URL.

#### Fixing an existing localhost registration

In the local setup, the saved **App address** remained `http://localhost:8080`, leaving existing
API clients with `http://localhost:8080/launch.php` and `http://localhost:8080/callback.php`.
When a launch starts on `https://openemr.test:9444` but OAuth returns to `http://localhost:8080`,
the callback is on a different browser origin and cannot retrieve the pending sign-in session.
The callback therefore reports that sign-in expired and links back to the localhost app.

Correct the saved setting and registrations in this order:

1. Open `https://openemr.test:9444/setup.php`, sign in to app administration, set **App address**
   to `https://openemr.test:9444`, and save.
2. Register again with the issuer `https://openemr.test:9443/apis/default/fhir`. This creates a
   new API client; it does not update the existing localhost clients.
3. In OpenEMR under **Admin → System → API Clients**, verify the new launch URI is
   `https://openemr.test:9444/launch.php` and its redirect URI is
   `https://openemr.test:9444/callback.php`. Enable the new client and disable obsolete clients
   whose launch or callback URI uses `localhost:8080`.
4. Return to app setup and press **Check**.
5. Sign in through **Health Apps** in the patient portal so OpenEMR supplies the portal launch
   context. The old HTTP launch URI is not eligible for that HTTPS-only portal card.

Manually set OpenEMR's **Site Address** (Admin → Config → Connectors) to
`https://openemr.test:9443`. Do not assume OpenEMR metadata advertises this URL before making that
change. Once saved, the expected FHIR base URL is
`https://openemr.test:9443/apis/default/fhir`; its SMART configuration supplies the OAuth endpoints.
Do not register an OAuth client as part of this infrastructure setup. To connect the app, enter that
full FHIR base URL in app setup. The app self-registers with OpenEMR; do not create a duplicate
client manually. Existing app setup's **Register again** action performs a new dynamic registration;
it does not update the existing client. Do not click **Register again** repeatedly: each successful
action can create another client. If you cannot identify the obsolete entry safely, ask an OpenEMR
administrator to confirm it. Registration alone does not mean the app is enabled or checked: until
the new client is enabled and **Check** succeeds, setup reports it as registered, not checked.

Stop only these local services with `docker compose stop app tls-proxy`; `docker compose down`
removes the containers but preserves the health-summary state volume.

1. **Copy** this folder to your web server, for example as `/var/www/html/health-summary`.
   - The web server must be able to write to `var/`: `chown www-data var` on Debian/Ubuntu, or the
     Apache user on your system.
   - Apache reads the included `.htaccess` files, which keep everything outside `public/` private.
     On nginx, point the site's root at `public/`.
2. **Open** `https://your-server/health-summary/public/setup.php`.
3. **Claim it.** Enter the setup key from `var/setup-key.txt`, so nobody else can claim a fresh
   install, and choose an administrator password.
4. **Connect OpenEMR.** Type your OpenEMR address, such as `https://ehr.example.org`. The app finds
   OpenEMR's FHIR API, registers itself, and asks only for what your OpenEMR offers.
5. **Enable it in OpenEMR** under **Admin → System → API Clients** ("My Health Summary"). Then press
   **Check** on the setup page; it confirms OpenEMR has enabled it.

Patients can now:
- open it from **Health Apps** in the patient portal, on an OpenEMR with the portal SMART launcher
  ([openemr/openemr#15272](https://github.com/openemr/openemr/pull/15272));
- or sign in on the app's own page, `…/public/index.php`, with their portal account. This works on
  any OpenEMR with SMART on FHIR.

### Test with a synthetic patient through the portal

Use only a synthetic/test patient. In your local OpenEMR, sign in as staff and open that patient's
chart. If portal access is not already authorized, go to **Dashboard → Demographics → Edit →
Choices**, set **Allow Patient Portal** to **Yes**, and save. In the patient's Dashboard header,
choose **Create Online Portal Credentials**; if credentials already exist, choose
**Reset Online Portal Credentials** instead. Save the generated credentials and give the patient
the displayed **Login User Name** and initial password. OpenEMR may attempt to email the credentials,
but do not rely on email delivery: use the credentials shown in the staff UI and check its reported
email status.

Open the patient portal using the address reachable in your local setup. The development Docker
environment commonly uses `http://localhost:8300/` for HTTP or `https://localhost:9300/` for HTTPS;
your host, ports, and configured OpenEMR Site Address may differ. Add `/portal/` to the base address
if it does not open the portal login directly. Sign in as the patient with the generated Login User
Name and initial password (and the trusted email too if your OpenEMR requires it). If the portal
requires an initial password update, complete the patient-side form with the current/initial
password, a new password, and its confirmation.

To validate a portal SMART launch, first make sure **My Health Summary** is enabled under
**Admin → System → API Clients** and the app setup page's **Check** succeeds. Then, as the patient,
open **Health Apps** in the portal and select the app's **Launch** button. Starting at the app's
direct URL tests app sign-in, not the portal's patient-bound launch.

### When OpenEMR launches from a different address

OpenEMR launches apps from its **Site Address** (Admin → Config → Connectors), which may not be the
address you connected with. If a patient tries to open the app from such an address, the app turns
them away, so a forged address can never receive a sign-in code. It then shows the address on the
setup page with an **Add it to this server** button. One click, and launches from there work too.
You can also add addresses yourself under **Other addresses OpenEMR launches from**.

### Settings

On the setup page:

- **App address:** detected on first run. Change it if the app sits behind a proxy, then press
  **Register again**.
- **Check OpenEMR's TLS certificate:** on by default. Turn it off only for a test OpenEMR with a
  self-signed certificate.
- **Administrator password.**

Everything is kept in `var/config.json`, which is git-ignored and never web-accessible. To start
over, delete `var/config.json`.

## Security

- **Confidential client:** `client_secret_post` with PKCE S256. The access token stays in the PHP
  session on the server, and the browser never sees it.
- **Issuer allowlist:** the app only launches against servers it is registered with, or addresses
  an administrator added. An unknown address is refused before any redirect.
- **Patient scopes only, read only:** `launch` for a portal launch, `launch/patient` for a sign-in
  on the app's page. OpenEMR binds a portal launch to the patient it was made for.
- **Documents:** fetched only from the patient's own OpenEMR. HTML and XML are reduced to text and
  never rendered. PDFs and other files are offered as downloads.
- **Page defaults:** a strict Content-Security-Policy with no inline script or style, CSRF tokens on
  every form, `Cache-Control: no-store`, HttpOnly SameSite cookies, and `Secure` cookies over HTTPS.
- **Setup:** claiming a fresh install needs the setup key from the server. The administrator
  password is stored hashed, and repeated wrong guesses are slowed down.

## How it works

| File | Role |
|---|---|
| `public/setup.php` | First-run claim, connecting servers, Check, addresses, settings. |
| `public/launch.php`, `public/callback.php` | SMART launch (portal or app sign-in) and the token exchange. |
| `public/index.php` | The summary, the sign-in page, and the print view (`?print=1`). |
| `public/section.php` | Lab results, vital signs, visits and notes, history. |
| `public/document.php`, `public/download.php` | One note or document; the FHIR download. |
| `src/Summary.php` | Reads 18 searches in parallel and turns each resource type into rows. |
| `src/Fhir.php`, `src/Http.php` | Parallel searches that follow next pages (up to 5 per search), and server-only Binary fetches. |
| `src/Smart.php`, `src/Setup.php`, `src/Config.php` | Discovery, registration and its check, PKCE, the token; setup; settings. |
| `src/Format.php`, `src/Sparkline.php` | Dates, values, ranges and lab flags; the SVG trend lines. |

The summary is cached in the session for five minutes. **Refresh** reads the record again.
A section that wasn't allowed, or that failed, says why while the rest still show.

## Test

The tests run in the same PHP Docker image as the app. Export the TLS paths used by Compose
(the files must already exist from the local TLS setup above), then run:

```bash
export COMPOSE_DISABLE_ENV_FILE=1
export OE_HEALTHSUMMARY_TLS_DIR="$HOME/.local/share/oe-health-summary/tls"
export MKCERT_CAROOT="$(mkcert -CAROOT)"
docker compose run --rm --no-deps app php tests/unit.php
docker compose run --rm --no-deps app php tests/e2e.php
```

If application or Dockerfile code has changed since the image was built, rebuild it first with
`docker compose build app`. The E2E test starts its app and mock-EHR PHP servers inside the test
container; it needs PHP's process functions and curl, both included in the app image.

`tests/e2e.php` runs the whole app against `tests/mock-ehr.php`, a stand-in for OpenEMR's SMART and
FHIR endpoints. It covers:

- the setup wizard: the setup key, the password, connecting a server, Check before and after OpenEMR
  enables the client, and adding an address;
- a sign-in on the app's page and a portal launch;
- every page, with a paged search;
- documents, including one on another server, which is never fetched;
- the download, the print view, and sign-out.

## License

GNU General Public License v3. See [LICENSE](LICENSE).
