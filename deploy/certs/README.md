Put the Cloudflare Origin CA certificate here (never commit it):

- `origin.pem`  the certificate (Cloudflare dashboard > SSL/TLS > Origin Server > Create Certificate; list your web and api host names, 15 years)
- `origin.key`  its private key (shown once; `chmod 600`)

See docs/cloudflare/CLOUDFLARE-SETUP.md, step 5.
