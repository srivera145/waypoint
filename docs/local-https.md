# Local HTTPS for waypoint.local

Browsers share a device's location only with a secure context: an `https://` page, or
`http://localhost`. Waypoint's turn-by-turn navigation and the map's "Locate me" need the
location, so the dev site has to be served over HTTPS.

This guide sets that up on Helm (Windows, Apache as the `HelmApache` service) with a locally
trusted certificate. Nothing here relaxes a security setting: Apache keeps `Require local`,
accepts only TLS 1.2 and 1.3, and Chrome checks the certificate normally.

## How waypoint.local is served

- Helm writes one `<VirtualHost *:80>` per site into
  `C:\Helm\resources\server\apache\conf\vhosts-helm.conf`, from `vhosts.json`. It rewrites that
  file on every start, Rescan and site change, so hand edits there are lost.
- The service runs `httpd.exe -k runservice` with `-f ...\conf\httpd-helm.conf` (registry:
  `HKLM\SYSTEM\CurrentControlSet\Services\HelmApache\Parameters\ConfigArgs`). Helm writes
  `httpd-helm.conf` only on first run and "Re-run setup". Other sites (Curbline, Hitch, Reel)
  already add their own `Include` lines to it, and this follows the same pattern.
- `waypoint.local` resolves through the hosts file (`127.0.0.1 waypoint.local`).

So the HTTPS vhost lives in this repository, at `deploy/apache/waypoint-https.conf`, and
`httpd-helm.conf` includes it.

## The certificate: a CA that can only sign for waypoint.local

mkcert would also work, but its root CA can sign a certificate for any name. If its key ever
leaked, it could impersonate any site to this machine. Instead, these steps make a small CA
with an X.509 **name constraint**: it is valid only for `waypoint.local` and its subdomains.
Chrome and Windows enforce the constraint, so even with its key, this CA can't vouch for any
other site.

The keys stay beside Apache's config, outside the repository:
`C:\Helm\resources\server\apache\conf\ssl\waypoint.local\`.

From Git Bash (OpenSSL 3 ships with Git for Windows):

```bash
D=/c/Helm/resources/server/apache/conf/ssl/waypoint.local
mkdir -p $D && cd $D

cat > ca.cnf <<'EOF'
[req]
distinguished_name = dn
prompt = no
x509_extensions = v3_ca
[dn]
CN = Waypoint Local Dev CA (waypoint.local only)
O = Waypoint development
[v3_ca]
basicConstraints = critical, CA:TRUE, pathlen:0
keyUsage = critical, keyCertSign, cRLSign
subjectKeyIdentifier = hash
nameConstraints = critical, permitted;DNS:waypoint.local, permitted;DNS:.waypoint.local
EOF

cat > server.cnf <<'EOF'
[req]
distinguished_name = dn
prompt = no
[dn]
CN = waypoint.local
[v3_server]
basicConstraints = critical, CA:FALSE
keyUsage = critical, digitalSignature, keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = DNS:waypoint.local
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid
EOF

openssl req -x509 -new -newkey rsa:3072 -nodes -keyout ca.key -out ca.crt -days 825 -sha256 -config ca.cnf
openssl req -new -newkey rsa:2048 -nodes -keyout server.key -out server.csr -config server.cnf
openssl x509 -req -in server.csr -CA ca.crt -CAkey ca.key -CAcreateserial -out server.crt -days 397 -sha256 -extfile server.cnf -extensions v3_server
rm server.csr

openssl verify -CAfile ca.crt server.crt          # server.crt: OK
openssl x509 -in ca.crt -noout -ext nameConstraints
```

The server certificate lasts 397 days, the longest browsers accept. To renew it, run the
`server.csr` and `server.crt` lines again and restart Apache. The CA lasts 825 days.

Limit the two keys to your account and SYSTEM, which Apache runs as (PowerShell):

```powershell
$d = 'C:\Helm\resources\server\apache\conf\ssl\waypoint.local'
foreach ($k in 'ca.key', 'server.key') { icacls "$d\$k" /inheritance:r /grant:r "$($env:USERNAME):F" "SYSTEM:F" }
```

## Trust the CA

For your Windows account only, no administrator needed. Chrome and Edge use this store:

```powershell
certutil -user -addstore Root 'C:\Helm\resources\server\apache\conf\ssl\waypoint.local\ca.crt'
```

Windows asks you to confirm, naming "Waypoint Local Dev CA (waypoint.local only)". That
prompt is Windows protecting the trust store, so answer it yourself. Firefox keeps its own
store: Settings → Privacy & Security → Certificates → View Certificates → Authorities →
Import `ca.crt`, trusting it for websites.

A phone on your network would need the same CA installed, but Apache only accepts this machine
(`Require local`), so that doesn't apply here.

## Wire it into Apache

1. The vhost is `deploy/apache/waypoint-https.conf`. It loads `mod_ssl` and
   `mod_socache_shmcb` only if nothing else has, listens on 443, and serves the same document
   root with the same `Require local`.
2. Back up `httpd-helm.conf`, then add this at its end:

   ```apache
   Include "C:/Helm/resources/server/sites/waypoint/deploy/apache/waypoint-https.conf"
   ```

3. Check the syntax, then restart the service. Interactive users may stop and start
   `HelmApache`, so no administrator is needed. The restart briefly drops every local site.

   ```powershell
   & 'C:\Helm\resources\server\apache\bin\httpd.exe' -t -f 'C:\Helm\resources\server\apache\conf\httpd-helm.conf'
   Restart-Service HelmApache
   ```

Plain `http://waypoint.local` keeps working. It just can't use geolocation.

## Check it

```bash
cd /c/Helm/resources/server/apache/conf/ssl/waypoint.local
echo | openssl s_client -connect waypoint.local:443 -servername waypoint.local -CAfile ca.crt -verify_hostname waypoint.local 2>/dev/null | grep -E "Protocol|Verify return"
#   Protocol  : TLSv1.3
#   Verify return code: 0 (ok)
curl --ssl-no-revoke -sI https://waypoint.local/login | head -1   # HTTP/1.1 200 OK
```

Git Bash's curl uses Windows' Schannel, which fails a private CA's certificate on the
revocation check (`CERT_TRUST_REVOCATION_STATUS_UNKNOWN`), because a dev CA publishes no
revocation list. `--ssl-no-revoke` skips only that check. Chrome doesn't hard-fail on it.

Then open https://waypoint.local/map. There should be no certificate warning, and "Locate me"
should ask for your location.

## When Helm is set up again

"Re-run setup" rewrites `httpd-helm.conf`. Add the `Include` line back and restart Apache.
The certificate and keys aren't touched.

## Undo

1. Delete the `Include` line from `httpd-helm.conf` (or restore
   `httpd-helm.conf.bak-20261120-pre-waypoint-https`) and restart `HelmApache`.
2. Remove the CA from your account's trust store:
   `certutil -user -delstore Root "Waypoint Local Dev CA (waypoint.local only)"`.
3. Delete `C:\Helm\resources\server\apache\conf\ssl\waypoint.local\`.

## Without HTTPS: localhost

Browsers also treat `http://localhost` as secure. If the certificate can't be installed, serve
Waypoint on a localhost port. Add a `<VirtualHost *:8091>` with `Listen 8091`, `ServerName
localhost`, the same document root and `Require local`, then open `http://localhost:8091/map`.
This setup didn't need that; HTTPS is in place.
