# Panel hook scripts

These scripts tell NELSIS CLOUD when something changes **directly on a panel** (for example a server
admin suspends an account in WHM). They are optional: every change made through NELSIS CLOUD is
already confirmed with the panel's API. Install `nelsis-notify.sh` at `/usr/local/bin/` on the panel
server and create `/etc/nelsis/webhook.conf` as described in the script.

Each request is signed with HMAC-SHA256. Requests are rejected if the timestamp is more than five
minutes off, and each event id is processed once. A webhook never changes our records itself: it
queues a read of the account from the panel API, and the result of that read is what we record.

## cPanel & WHM (standardized hooks)

Register the script for the account events, as root:

```bash
for e in Whostmgr::Accounts::suspendacct Whostmgr::Accounts::unsuspendacct Whostmgr::Accounts::Remove Whostmgr::Accounts::change_package; do
  /usr/local/cpanel/bin/manage_hooks add script /usr/local/bin/nelsis-cpanel-hook.sh --manual --category Whostmgr --event "${e#Whostmgr::}" --stage post
done
```

`nelsis-cpanel-hook.sh` reads the hook's JSON from standard input and calls `nelsis-notify.sh` with the
event and the `user` field (see cPanel's "Guide to Standardized Hooks" for the input format of each
event on your version).

## Plesk (Event Manager)

In **Tools & Settings → Event Manager**, add handlers for *Subscription suspended*, *Subscription
resumed*, *Subscription deleted* and *Physical hosting updated*, run as root, with commands like:

```bash
/usr/local/bin/nelsis-notify.sh account.suspended "$NEW_SYSTEM_USER"
```

(The environment variable names available to each event are listed in Plesk's Event Manager
documentation; use the one that holds the subscription's system user.)

## DirectAdmin (custom scripts)

DirectAdmin runs scripts from `/usr/local/directadmin/scripts/custom/` with the username in `$username`:

```bash
# /usr/local/directadmin/scripts/custom/user_suspend_post.sh
#!/bin/sh
/usr/local/bin/nelsis-notify.sh account.suspended "$username"
```

Likewise `user_unsuspend_post.sh` (account.unsuspended) and `user_destroy_post.sh` (account.removed).
Make them executable and owned by `diradmin`.

These hook names and variables come from each panel's documentation. Check them against your panel
version when you install the scripts.
