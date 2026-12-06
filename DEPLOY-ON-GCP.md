# Deploying Ticketforge on a Google Cloud VM

A record of how the production server for Ticketforge was prepared on Google Compute Engine (GCE), following
GUIDE.md Steps 13–14 with the changes Google Cloud needs. Done on 2026-12-06.

Deployment model: **one VM = the `production` environment**, deployed by GitHub Actions when a `v*` tag is pushed
(`.github/workflows/deploy.yml` → `deploy-to-server.yml` → `deploy/scripts/deploy.sh`). There is no staging server yet,
and no domain: the site uses a free [sslip.io](https://sslip.io) hostname that resolves to the server's IP.

> This repository is public. The Google account and project ID are deliberately left out of this file; replace
> `<ACCOUNT>` and `<PROJECT_ID>` with your own. Never put `.env` values or private keys in this file.
>
> **Replace the placeholders with your own values:**
>
> | Placeholder | What it is | Example | Where to find yours |
> |---|---|---|---|
> | `<STATIC_IP>` | the VM's reserved external IP, with dots (for SSH and gcloud) | `203.0.113.10` | `gcloud compute addresses list $G` |
> | `<STATIC_IP_DASHED>` | the same IP with dashes, used in the sslip.io hostname | `203-0-113-10` | write the IP with `-` instead of `.` |
> | `<VM_NAME>` | the Compute Engine VM | `wordpress-php` | `gcloud compute instances list $G` |
> | `<BOOT_DISK>` | its boot disk (usually named after the VM) | `instance-wordpress-php` | `gcloud compute disks list $G` |
> | `<DATA_DISK>` | the extra disk for data | `disk-20261206-135958` | `gcloud compute disks list $G` |
> | `<ADDRESS_NAME>` | the reserved static IP's name (you choose it) | `wordpress-php-ip` | `gcloud compute addresses list $G` |
> | `<ADMIN_EMAIL>` | the WordPress admin's email, used once at install | `you@example.com` | your choice; change later in wp-admin → Profile |
>
> The zone `us-central1-a` and region `us-central1` are the ones used here; use your VM's.

## The server

| Item | Value |
|---|---|
| VM | `<VM_NAME>`, zone `us-central1-a` |
| Machine type | `e2-medium` (2 vCPU, 4 GB RAM), x86_64 |
| OS | Debian 13 (trixie) |
| Boot disk | `<BOOT_DISK>`, 10 GB pd-balanced (OS only) |
| Data disk | `<DATA_DISK>`, 64 GB pd-balanced, mounted at `/mnt/disks/data` (all Docker data) |
| Static IP | `<STATIC_IP>`, reserved as `<ADDRESS_NAME>` |
| Site address | `https://<STATIC_IP_DASHED>.sslip.io` |
| Swap | 1 GB `/swapfile` |
| Docker | 28.5.2 (held with `apt-mark hold`; updated from 28.5.1 in step 10), storage driver `overlay2`, Compose v5.8.1 |
| Deploy user | `deploy` (docker group, key-only login), app folder `/opt/ticketforge` |
| SSH host key | `SHA256:NFq3IB/7zcQvNuc/8dSlnyMWZymEKgH4SxyNm061TMM` (ED25519) |
| Deploy key | `~/.ssh/tf_deploy` on the workstation, `SHA256:8HtXCjBDxvzMfyqOnmdaKsdi+kc7dLhQ+WCsrLGF0Hk` |

Approximate cost: e2-medium about US$25/month while running, the static IP about US$3/month, the 64 GB data disk
about US$6/month (disks and the IP bill even while the VM is stopped).

All `gcloud` commands below take the same flags; set them once:

```bash
G="--account <ACCOUNT> --project <PROJECT_ID>"
```

## 1. Google Cloud resources (done in the console / gcloud)

A new VM gets an **ephemeral** IP that changes when it stops and starts, and the default network only opens SSH.

```bash
# Web ports, only for VMs that carry the tag
gcloud compute firewall-rules create ticketforge-web --network default \
  --allow tcp:80,tcp:443,udp:443 --source-ranges 0.0.0.0/0 --target-tags ticketforge-web $G
gcloud compute instances add-tags <VM_NAME> --tags ticketforge-web --zone us-central1-a $G

gcloud compute instances start <VM_NAME> --zone us-central1-a $G

# Keep the IP the VM received: promote it to a reserved static address
gcloud compute addresses create <ADDRESS_NAME> --region us-central1 --addresses <STATIC_IP> $G
```

Why not `ufw` as in GUIDE.md: on GCE the VPC firewall already filters traffic, and enabling `ufw` without allowing
SSH first locks you out of the VM. Port 22 stays open through the default `default-allow-ssh` rule.

Check:

```bash
gcloud compute instances describe <VM_NAME> --zone us-central1-a $G \
  --format='table(status,networkInterfaces[0].accessConfigs[0].natIP,tags.items.list())'
# RUNNING  <STATIC_IP>  ticketforge-web
```

## 2. Format and mount the 64 GB data disk

A newly attached disk is blank. Linux names (`sda`, `sdb`) can swap between boots, so the disk is addressed by its
stable Google ID and mounted by UUID.

Inspect first (no changes):

```bash
gcloud compute ssh <VM_NAME> --zone us-central1-a $G --command \
  'lsblk -o NAME,SIZE,TYPE,FSTYPE,MOUNTPOINTS,SERIAL; sudo blkid; ls -l /dev/disk/by-id/ | grep google'
# sda  64G disk  (no FSTYPE)  <DATA_DISK>   ← blank
# sdb  10G disk               <BOOT_DISK>  ← boot disk
```

Format (refuses to run if the disk has any filesystem signature), mount, and make it permanent:

```bash
D=/dev/disk/by-id/google-<DATA_DISK>
if sudo blkid -p "$D" >/dev/null 2>&1 || [ -n "$(sudo wipefs -n "$D")" ]; then echo "ABORT: disk is not blank"; exit 1; fi
sudo mkfs.ext4 -q -m 0 -L data -E lazy_itable_init=0,lazy_journal_init=0,discard "$D"
sudo mkdir -p /mnt/disks/data
UUID=$(sudo blkid -s UUID -o value "$D")
echo "UUID=$UUID /mnt/disks/data ext4 discard,defaults,nofail 0 2" | sudo tee -a /etc/fstab
sudo systemctl daemon-reload && sudo mount /mnt/disks/data
sudo mkdir -p /mnt/disks/data/docker
sudo findmnt --verify --tab-file /etc/fstab     # "Success, no errors or warnings detected"
```

- `-m 0`: no space reserved for root (it's a data disk). `discard`: lets Google reclaim freed blocks.
- `nofail`: the VM still boots if the disk is ever detached.
- Result: `/dev/sda 63G ... /mnt/disks/data`, fstab entry `UUID=25b6c22f-d082-42de-8dc0-bdb569235a99`.

## 3. Install Docker with its data on the data disk

`data-root` is set **before** installing, so containers and volumes (database, uploads, Caddy certificates)
land on the 64 GB disk from the start.

> **The server now runs Docker 28.5.2, not 29.** The install below gave Docker 29, whose containerd image store
> ignores `data-root` for images, so they landed on the boot disk. Step 9 switched to Docker 28, which stores
> everything under `data-root`. For a new server, use the Docker 28 commands from step 9 straight away.

```bash
sudo mkdir -p /etc/docker
echo '{ "data-root": "/mnt/disks/data/docker", "log-driver": "json-file", "log-opts": { "max-size": "10m", "max-file": "3" } }' \
  | sudo tee /etc/docker/daemon.json
curl -fsSL https://get.docker.com -o /tmp/get-docker.sh && sudo sh /tmp/get-docker.sh
sudo systemctl enable --now docker
```

Check:

```bash
sudo docker info --format '{{.DockerRootDir}}'   # /mnt/disks/data/docker
sudo docker version --format '{{.Server.Version}}' # 29.10.1 at first; 28.5.1 after step 9; 28.5.2 after step 10
docker compose version                             # v5.8.1
sudo docker run --rm hello-world                   # "Hello from Docker!"
```

## 4. Deploy user, deploy key, app folder, swap

GitHub Actions logs in as `deploy` with a key used for nothing else.

On the workstation (no passphrase, because CI uses it unattended):

```bash
ssh-keygen -t ed25519 -N '' -C 'ticketforge-github-deploy' -f ~/.ssh/tf_deploy
```

On the server (the public key was passed in from `~/.ssh/tf_deploy.pub`):

```bash
sudo adduser --disabled-password --gecos '' deploy
sudo usermod -aG docker deploy                      # note: docker group = root-equivalent
sudo install -d -m 700 -o deploy -g deploy /home/deploy/.ssh
echo '<contents of tf_deploy.pub>' | sudo tee /home/deploy/.ssh/authorized_keys
sudo chown deploy:deploy /home/deploy/.ssh/authorized_keys && sudo chmod 600 /home/deploy/.ssh/authorized_keys
sudo install -d -o deploy -g deploy -m 750 /opt/ticketforge

sudo fallocate -l 1G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

SSH hardening needed no change: Google's Debian image already has `permitrootlogin no` and
`passwordauthentication no` (check with `sudo sshd -T | grep -E '^(permitrootlogin|passwordauthentication)'`).

Check the deploy login from the workstation:

```bash
ssh -i ~/.ssh/tf_deploy -o IdentitiesOnly=yes deploy@<STATIC_IP> 'whoami; docker ps'
# deploy
```

Verify the host key before trusting it. `ssh-keyscan` output is only safe to store if its fingerprint matches what
the server reports over an already trusted channel (`gcloud compute ssh`):

```bash
ssh-keyscan -t ed25519 <STATIC_IP> | ssh-keygen -lf -
gcloud compute ssh <VM_NAME> --zone us-central1-a $G --command 'ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub'
# both: SHA256:NFq3IB/7zcQvNuc/8dSlnyMWZymEKgH4SxyNm061TMM
```

## 5. Production `.env` on the server

Generated on the workstation with random database passwords and salts, edited, copied to the server, then the local
copy destroyed. The real file exists only at `/opt/ticketforge/.env` (owner `deploy`, mode `600`).

```bash
umask 077
bin/make-env.sh deploy/.env.production.example /tmp/prod.env     # replaces every 'generateme' with a random secret
sed -i \
  -e 's|^SITE_ADDRESS=.*|SITE_ADDRESS=<STATIC_IP_DASHED>.sslip.io|' \
  -e 's|^WP_HOME=.*|WP_HOME=https://<STATIC_IP_DASHED>.sslip.io|' \
  -e 's|^ADMIN_EMAIL=.*|ADMIN_EMAIL=<ADMIN_EMAIL>|' \
  -e 's|^APP_IMAGE=.*|APP_IMAGE=ghcr.io/alancj731/ticketforge-app|' \
  -e 's|^WEB_IMAGE=.*|WEB_IMAGE=ghcr.io/alancj731/ticketforge-web|' \
  -e 's|^SMTP_HOST=.*|SMTP_HOST=|' -e 's|^SMTP_SECURE=.*|SMTP_SECURE=|' \
  -e 's|^MAIL_FROM=.*|MAIL_FROM=wordpress@<STATIC_IP_DASHED>.sslip.io|' /tmp/prod.env
grep -c generateme /tmp/prod.env                                  # 0

scp -i ~/.ssh/tf_deploy /tmp/prod.env deploy@<STATIC_IP>:/opt/ticketforge/.env
ssh -i ~/.ssh/tf_deploy deploy@<STATIC_IP> 'chmod 600 /opt/ticketforge/.env'
shred -u /tmp/prod.env
```

- SMTP is left empty for now: the site works, but sends no email.
- To read or change it later: `ssh -i ~/.ssh/tf_deploy deploy@<STATIC_IP>`, then `nano /opt/ticketforge/.env`, then
  `docker compose -f compose.prod.yml --env-file .env up -d`. Never change `DB_PASSWORD`/`DB_ROOT_PASSWORD` after the
  first deploy (MariaDB only reads them when it creates the database).
- Keep a copy of the file in a password manager: the database passwords are needed to restore a backup elsewhere.

## 6. GitHub settings

Done with the `gh` CLI on `alancj731/ticketforge-wordpress` (same as Settings in the web UI):

```bash
R=alancj731/ticketforge-wordpress
gh variable set PRODUCTION_HOST --repo $R --body <STATIC_IP>

# Environment "production": you must approve each deploy; only tags matching v* may deploy to it
gh api -X PUT repos/$R/environments/production --input - <<'JSON'
{"reviewers":[{"type":"User","id":<YOUR_GITHUB_USER_ID>}],"prevent_self_review":false,
 "deployment_branch_policy":{"protected_branches":false,"custom_branch_policies":true}}
JSON
gh api -X POST repos/$R/environments/production/deployment-branch-policies -f name='v*' -f type=tag

gh secret set SSH_PRIVATE_KEY --repo $R --env production < ~/.ssh/tf_deploy
gh secret set SSH_KNOWN_HOSTS --repo $R --env production < known_hosts_verified   # the checked ssh-keyscan line
gh variable set SITE_URL --repo $R --env production --body https://<STATIC_IP_DASHED>.sslip.io
```

`<YOUR_GITHUB_USER_ID>` comes from `gh api user --jq .id`. `STAGING_HOST` is not set, so the staging job is skipped.

## 7. First release: `v0.1.0`

```bash
git tag -a v0.1.0 -m "First production release" dev
git push origin v0.1.0
```

The Deploy workflow ran CI (all jobs green), built and pushed `ghcr.io/alancj731/ticketforge-{app,web}:sha-e926109`
(also tagged `0.1.0` and `0.1`), then the `production` job waited for approval.

**The very first deploy was run by hand over SSH, before approving the job.** Reason: on a fresh install,
`deploy.sh` runs `wp core install` without a password, and WP-CLI then prints `Admin password: …`. This repository is
public, so GitHub Actions logs are public: the pipeline would have published the admin password. Running the first
deploy from a private terminal (and masking that line) avoids it; later deploys never install, so they print nothing
secret.

```bash
# The release images are public, so the server needs no registry login (checked with an anonymous docker pull)
scp -i ~/.ssh/tf_deploy deploy/compose.prod.yml deploy/scripts/*.sh deploy@<STATIC_IP>:/opt/ticketforge/
ssh -i ~/.ssh/tf_deploy deploy@<STATIC_IP> \
  "cd /opt/ticketforge && HEALTH_TIMEOUT=180 ./deploy.sh sha-e926109 2>&1 | sed -E 's/(Admin password:).*/\1 [hidden]/'"
```

`HEALTH_TIMEOUT=180` gives Caddy time to obtain the first Let's Encrypt certificate. The run pulled the images,
started db → redis → app → web + cron in health-check order, installed WordPress, activated the plugins and theme,
ran migrations (schema version 2) and passed the HTTPS health check:
`Release sha-e926109 is live at https://<STATIC_IP_DASHED>.sslip.io`.

Then the waiting `production` job was approved (Actions tab, or
`gh api -X POST repos/$R/actions/runs/<RUN_ID>/pending_deployments -F 'environment_ids[]=<ENV_ID>' -f state=approved`).
It redeployed the same tag through the normal pipeline: database backup, pull, start, migrate, health check. Its log
contains no password.

## 8. Verification (all passed)

```bash
H=https://<STATIC_IP_DASHED>.sslip.io
curl -sI $H                       # HTTP/2 200, strict-transport-security, x-content-type-options: nosniff, x-frame-options
curl -s -o /dev/null -w '%{http_code}\n' $H/xmlrpc.php      # 404 (also /.env and /wp/readme.html)
curl -s $H/wp-json/ticketforge/v1/health
# {"status":"ok","checks":{"database":"ok","schema":"ok","object_cache":"ok"}}
echo | openssl s_client -connect <STATIC_IP>:443 -servername <STATIC_IP_DASHED>.sslip.io 2>/dev/null \
  | openssl x509 -noout -issuer -enddate                      # Let's Encrypt, valid 90 days, renewed by Caddy

ssh -i ~/.ssh/tf_deploy deploy@<STATIC_IP> 'cd /opt/ticketforge && docker compose -f compose.prod.yml ps; cat .current-tag; ls backups/'
# app, db, redis, web healthy; cron up; current tag sha-e926109; backups/db-<date>.sql.gz from the pipeline deploy
```

## 9. Switch to Docker 28 so images live on the data disk

After the first release, the 64 GB disk held only 168 MB while the boot disk was 57 % full. `docker info` showed the
storage driver `overlayfs` with `io.containerd.snapshotter.v1`: Docker 29 hands images to **containerd**, which keeps
them in its own folder, `/var/lib/containerd` (1.3 GB, on the boot disk). Docker's `data-root` only covers what
Docker itself manages (containers, volumes, networks). Docker 28 still stores image layers itself (`overlay2`) under
`data-root`, so everything ends up on the data disk.

The volumes (database, uploads, certificates) are kept throughout; only containers and images are recreated.
`/opt/ticketforge` is readable only by `deploy`, so those commands run as `deploy`.

```bash
# On the server, as your sudo user (gcloud compute ssh <VM_NAME> --zone us-central1-a $G)
sudo -u deploy bash -c "cd /opt/ticketforge && ./backup.sh"                   # safety backup first
sudo -u deploy bash -c "cd /opt/ticketforge && docker compose -f compose.prod.yml --env-file .env down"   # no -v: volumes stay
sudo docker image prune -af                                                    # frees 1.3 GB on the boot disk

V=5:28.5.1-1~debian.13~trixie                                                  # newest 28.x: apt-cache madison docker-ce
sudo apt-get install -y --allow-downgrades docker-ce=$V docker-ce-cli=$V
sudo apt-mark hold docker-ce docker-ce-cli                                     # so "apt upgrade" won't bring 29 back

echo '{ "data-root": "/mnt/disks/data/docker", "features": { "containerd-snapshotter": false },
  "log-driver": "json-file", "log-opts": { "max-size": "10m", "max-file": "3" } }' | sudo tee /etc/docker/daemon.json
sudo systemctl restart docker

sudo docker info --format '{{.Driver}} {{.DockerRootDir}}'    # overlay2 /mnt/disks/data/docker
sudo docker volume ls                                          # the four ticketforge-prod_* volumes must be listed
```

`"containerd-snapshotter": false` is already the default on Docker 28; it is written down so the behaviour stays the
same if Docker is ever upgraded. Check the volumes **before** deploying: if they were missing, the stack would start on
an empty database and `deploy.sh` would install a fresh WordPress.

Redeploy as `deploy` (from the workstation). `deploy.sh` refuses to continue when its pre-deploy backup fails, and the
backup needs the database container running, so start the stack first:

```bash
ssh -i ~/.ssh/tf_deploy deploy@<STATIC_IP>
cd /opt/ticketforge
IMAGE_TAG=sha-e926109 docker compose -f compose.prod.yml --env-file .env up -d --wait --wait-timeout 180
./deploy.sh sha-e926109        # backup, pull, start, migrate ("Nothing to do"), health check; no reinstall
```

Result:

| | Before (Docker 29.10.1) | After (Docker 28.5.1) |
|---|---|---|
| Image layers | `/var/lib/containerd`, 1.3 GB on the boot disk | `/mnt/disks/data/docker/overlay2`, 2.2 GB on the data disk |
| `/var/lib/containerd` | 1.3 GB | 1.6 MB |
| Boot disk used | 57 % | 44 % |
| Data disk used | 168 MB | 1.1 GB (2 %) |
| Site | healthy | healthy, same database (no reinstall) |

## 10. Updating Docker within 28.x (done: 28.5.1 → 28.5.2)

Docker stays on the 28.x line, held so that `apt upgrade` cannot move it to 29. Check for a newer 28.x now and then,
and install it on purpose. Docker restarts during the install, so the site is down for about 30 seconds; the
containers come back by themselves (`restart: unless-stopped`).

```bash
# On the server, as your sudo user
sudo apt-get update
apt-cache madison docker-ce | awk '{print $3}' | grep '^5:28' | head -3     # newest 28.x first

sudo -u deploy bash -c "cd /opt/ticketforge && ./backup.sh"                 # safety backup
sudo apt-get install -y --allow-change-held-packages \
  docker-ce=5:28.5.2-1~debian.13~trixie \
  docker-ce-cli=5:28.5.2-1~debian.13~trixie                                 # write the version out in full
sudo apt-mark hold docker-ce docker-ce-cli                                  # the install drops the hold: set it again
```

Check:

```bash
sudo docker version --format '{{.Server.Version}}'            # 28.5.2
apt-mark showhold                                              # docker-ce, docker-ce-cli
sudo docker info --format '{{.Driver}} {{.DockerRootDir}}'    # overlay2 /mnt/disks/data/docker
sudo -u deploy bash -c "cd /opt/ticketforge && docker compose -f compose.prod.yml ps"   # app, db, redis, web healthy
curl -s https://<STATIC_IP_DASHED>.sslip.io/wp-json/ticketforge/v1/health                # "status":"ok"
```

Docker generally maintains only its newest major version, so 28.x may get few or no further releases. The long-term
option is Docker 29 with `"features": { "containerd-snapshotter": false }` (already in `daemon.json`), which keeps
images in `data-root`: unhold, install the latest 29.x, and confirm `docker info` still shows
`overlay2 /mnt/disks/data/docker`. Not tried on this server yet.

## 11. Public demo logins

Anyone can try the site with two shared accounts, shown on the front page and the login page:

| Login | Password | Role | Can |
|---|---|---|---|
| `developer` | `tryme` | Developer | view, create and edit all tickets, move them between columns, assign |
| `reporter` | `tryme` | Reporter | view tickets, create tickets, edit their own |

Safeguards:

| Safeguard | How |
|---|---|
| No profile page (it redirects to the home page; the menu and toolbar links are removed), no changes to their own account through the API, no password resets or application passwords | `web/app/mu-plugins/ticketforge-site.php`, switched on by `DEMO_LOGINS` in `.env` |
| Logins restored every 15 minutes (password, email, name, role) | `demo-reset.sh users` in the `deploy` user's crontab |
| No file uploads | `upload_files` denied to both accounts by `demo-reset.sh` |
| Sample data | project `DEMO` with 8 tickets in all four statuses |
| Nightly reset (03:30 UTC) | `demo-reset.sh all` deletes the `DEMO` project's tickets only, through Ticketforge's own service, and recreates the samples |

Setup on the server, as `deploy` (the script ships in `deploy/scripts/` and is uploaded with every release):

```bash
cd /opt/ticketforge
echo 'DEMO_LOGINS="developer:tryme,reporter:tryme"' >> .env      # turns on the notice and the profile lock (needs a release with this code)
./demo-reset.sh all                                              # create the users, the DEMO project and sample tickets
crontab -e
# */15 * * * * cd /opt/ticketforge && ./demo-reset.sh users >>demo-reset.log 2>&1
# 30 3 * * *   cd /opt/ticketforge && tail -n 500 demo-reset.log >demo-reset.log.tmp 2>/dev/null; mv -f demo-reset.log.tmp demo-reset.log; ./demo-reset.sh all >>demo-reset.log 2>&1
```

To turn the demo off: empty `DEMO_LOGINS` in `.env` and restart (`docker compose -f compose.prod.yml up -d`), remove the two
crontab lines, and delete the users (`wp user delete developer reporter --reassign=admin`).

Note: other demo visitors see what each one types. Tickets created in other projects by the demo accounts are not
removed by the nightly reset.

## 12. Security fixes after review

**GitHub Actions pinned to commits.** Every third-party action in `.github/workflows/` is referenced by a full commit
SHA with its version as a comment, e.g. `actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1`. A tag
like `@v7` can be moved by whoever controls (or hijacks) that action's repository; a SHA cannot. Dependabot's weekly
`github-actions` update bumps the SHA and the comment together. Pin new actions the same way:

```bash
gh api repos/<owner>/<action>/commits/<tag> --jq .sha
```

**Login attempts limited** (`web/app/mu-plugins/ticketforge-login-limit.php`). After 5 failed logins from one address
within 15 minutes, that address can't log in for 15 minutes, even with the right password. It covers the login form
and application passwords; XML-RPC is already blocked. The address is the one Caddy sees (checked on this server: real
visitor IPs reach PHP, and a forged `X-Forwarded-For` is ignored). A successful login does not reset the count, because
the public demo password would otherwise let anyone keep guessing the admin password. With Redis the count is atomic, so
parallel guesses can't slip past the limit.

Locked yourself out? Wait 15 minutes, or clear all locks (and the rest of the object cache) as `deploy`:

```bash
cd /opt/ticketforge && docker compose -f compose.prod.yml exec app wp cache flush
```

## Gotchas met on the way

- **The VM had two disks.** `instances describe --format='value(disks[0]...)'` shows only the boot disk; list all
  with `gcloud compute disks list $G`.
- **`swapon: command not found`** when run as a normal user over SSH: it lives in `/sbin`. Use `sudo /sbin/swapon --show`.
- **gcloud account/project.** The default gcloud configuration pointed at a project the active account couldn't
  read. Pass `--account` and `--project` explicitly (the `$G` variable) instead of changing the global config.
- **Admin password in public logs** on the first deploy: see step 7.
- **Docker 29's `data-root` does not move images.** Docker 29 uses the containerd image store, which keeps image
  layers in `/var/lib/containerd` on the **boot disk**. Fixed by switching to Docker 28 (step 9). On Docker 29 the
  alternatives are `"features": { "containerd-snapshotter": false }` in `daemon.json`, or setting `root` in
  `/etc/containerd/config.toml` to a folder on the data disk.
- **`apt upgrade` would bring Docker 29 back** unless the packages are held: `apt-mark showhold` must list
  `docker-ce` and `docker-ce-cli`. Release them with `sudo apt-mark unhold docker-ce docker-ce-cli` to upgrade on purpose.
- **A held package won't change version** (`apt-get install docker-ce=<version>` fails or does nothing while held).
  Use `--allow-change-held-packages` for that one install, and then **hold again**: the install drops the hold, and
  `apt-mark showhold` prints nothing until you do.
- **A typo in the version** (`E: Version '…trixie4' … was not found`, plus confusing "is not available" messages):
  copy the version exactly as `apt-cache madison` prints it, and check it with
  `apt-cache madison docker-ce | grep -F '<version>'` before installing.
- **`deploy.sh` stops if the stack is down** (`service "db" is not running`): its first step is a database backup,
  and a failed backup aborts the deploy. Start the stack with `docker compose … up -d --wait` first.
- **`cd /opt/ticketforge: Permission denied`** for your own sudo user: the folder is `750` and owned by `deploy`.
  Run commands there with `sudo -u deploy bash -c "cd /opt/ticketforge && …"`.

## Still to do

1. ~~Set the admin password~~ **Done.** Set as `deploy` with
   `cd /opt/ticketforge && docker compose -f compose.prod.yml exec app wp user update admin --prompt=user_pass`
   (typed at the prompt, never in history or logs; no SMTP, so a reset email couldn't be used). Keep it in a password
   manager; change the admin email in wp-admin → Profile if needed.
2. **Docker updates:** Docker is held at 28.5.2. Check for newer 28.x releases now and then (step 10), and decide
   when to move to Docker 29 with the containerd image store turned off.
3. **SMTP** for notification emails: fill `SMTP_*` and `MAIL_FROM` in `.env` with a mail provider, then restart.
4. **Next releases:** `git tag v0.1.1 && git push origin v0.1.1`, approve in the Actions tab. Rollback: Actions →
   Deploy → Run workflow with an earlier `sha-…` tag, or `./deploy.sh sha-…` on the server.
5. **Off-server backups:** copy `/opt/ticketforge/backups` (and `./backup.sh --uploads`) to Cloud Storage regularly,
   or enable scheduled snapshots of `<DATA_DISK>`.
