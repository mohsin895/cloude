# ResourceCard

One purchased service (VPS, hosting account, domain, mailbox) with its status, key facts and quick actions.

- Show at most four meta facts; infrastructure values (`mono`) are IPs, hostnames, order IDs.
- Only offer actions the provider adapter declares as supported (capability flags from the API); hide the rest rather than disabling them.
- Pass `href` to make the whole card open the service page; actions stay independently clickable.
