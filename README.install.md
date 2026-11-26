# Persoc installation

Persoc is installed as a system service on lab machines. It is the local agent that:

- reports machine/user activity to Distrans;
- retrieves and applies the remote deadlist with nftables and a local DNS guard;
- asks Distrans whether the current machine is in exam mode;
- applies the exam firewall;
- warns users during the 10 minutes before an exam and terminates sessions that are not allowed in the current state.

Persoc is not a user-facing command. It is meant to run as `root`, because it needs access to nftables, session termination and system activity information.

## Debian package behaviour

The Debian package installs:

- the PHP sources in `/usr/lib/persoc/`;
- the launcher in `/usr/libexec/persoc`;
- the default configuration in `/etc/persoc/persoc.dab`;
- the configuration overlay directory `/etc/persoc/conf.d/`;
- the systemd service `persoc.service`;
- the on-demand worker `persoc-upgrade.service` and `/usr/libexec/persoc-upgrade`;
- the log directory `/var/log/persoc/`;
- an empty `/etc/persoc/deadlist.csv` if no local deadlist already exists;
- `/root/.ssh/ihk` as an Ed25519 key if it does not already exist;
- `/etc/persoc/ihk.pub`, a root-owned readable copy of the public key to authorize on Distrans;
- a logrotate rule for `/var/log/persoc/persoc.log`.

Infosphère can request an upgrade from its workstation inventory. Persoc receives
the request in its next activity exchange with Distrans, normally every five
seconds, and launches the worker. The worker runs
`/usr/libexec/huile-auto-upgrade --force`, using Huile's installed package list.
It keeps its request id and result in `/var/lib/persoc/upgrade.json` and reports
them back to Distrans.

The worker runs independently of the main Persoc daemon. Debian's service
maintenance excludes this worker so updating Persoc can complete while the
daemon restarts. The request id prevents repeating a completed operation when an
acknowledgement is lost. An unstarted request expires after fifteen minutes.

Install the updated Persoc package on each workstation once before using this
action. Publish the updated Huile package as well so a simultaneous upgrade
returns a temporary failure instead of reporting completion. The worker output
is available with `journalctl -u persoc-upgrade.service`.

With debhelper/systemd integration, `persoc.service` is installed as a normal system service. On a systemd machine, it can be managed with:

```sh
sudo systemctl status persoc.service
sudo systemctl enable --now persoc.service
sudo systemctl restart persoc.service
sudo journalctl -u persoc.service -f
```


The package does not know how to authorize the generated SSH key on the Distrans server. After installation, copy `/etc/persoc/ihk.pub` into the Distrans-side authorized keys for the `distrans` endpoint.

The Debian maintainer scripts are expected to let debhelper enable/start `persoc.service` automatically. If service start is blocked by local policy, the manual command remains `sudo systemctl enable --now persoc.service`.

## Required configuration

Persoc loads its configuration through `mergeconf`.

Configuration lookup order is:

1. `./persoc.dab` when running from the source tree;
2. `$HOME/persoc.dab`;
3. `/etc/persoc/persoc.dab`.

The package installs `/etc/persoc/persoc.dab`. Local overrides can be placed in `/etc/persoc/conf.d/`, because the default file contains:

```dab
@include "conf.d/"
```

The most important fields are:

```dab
Distrans = "192.168.200.1"
Deadlist = "/etc/persoc/deadlist.csv"
LogFile = "/var/log/persoc/persoc.log"
LocalUser = "technocore"
Custom = "192.168.200.1"

[SSH
  User = "distrans"
  Port = 4422
  IdentityFile = "/root/.ssh/ihk"
]

[Intervals
  Tick = 1
  Activity = 5
  Intruders = 5
  Deadlist = 59
]

[Activity
  Enabled = true
  TTYRecentSeconds = 120
  IdlePenaltySeconds = 1800
  RecentFileSeconds = 900
  FilesystemScanEvery = 30
  MaxScanDepth = 6
  MaxScanFiles = 5000
  SuspiciousAfterSeconds = 900
  HomePattern = "/home/users/%u"
]
```

`Distrans` is the host contacted through SSH by `send_data()`.

`Custom` is an allowlist used by the exam firewall. It should contain the endpoints that must remain reachable during an exam, in addition to Distrans itself.

`LocalUser` is the local maintenance account and is exempt from the exam session and network policy.
Persoc uses `loginctl` to detect graphical and student terminal sessions. It opens an `xmessage`
dialog on Huile's X11 sessions and writes directly to local text consoles. Ordinary SSH sessions
receive neither notices nor restrictions. Persoc terminates only the identified session, even if
the same account is also connected remotely. During a scheduled exam, permitted local sessions use
one of the `.exam` accounts from Distrans. A malformed response leaves the current firewall state
in place.

`Deadlist` is the local CSV file written by `get_new_deadlist()` and read by `firewall_deadlist()`. The package creates an empty `/etc/persoc/deadlist.csv` on install so that the first service start does not fail before the first successful refresh.

Hostname deadlist entries are also enforced through a private `dnsmasq` instance. Persoc runs it on loopback port `53535`, redirects classic DNS (TCP/UDP 53) from other users to it with nftables, and returns NXDOMAIN for the blocked domain and all its subdomains. The existing resolved-IP nftables sets remain active as a second line of defence.

The default DNS guard configuration is:

```dab
[DNS
  Enabled = true
  Port = 53535
  ConfigFile = "/etc/persoc/dnsmasq.conf"
  PidFile = "/run/persoc-dnsmasq.pid"
  User = "nobody"
  Group = "nogroup"
  BrowserPolicies = true
]
```

When `BrowserPolicies` is enabled, Persoc also forces Firefox and Chromium/Chrome to disable DNS-over-HTTPS. Firefox's system policy is merged into `/etc/firefox/policies/policies.json`; Chromium and Chrome get independent `persoc.json` managed-policy files. Existing unrelated Firefox policies are preserved. Browser processes already running when the policy is first installed should be restarted.

`Activity` configures the refined real-work estimator used inside `log_activity`. The old fields remain present in packets, but each user may also carry optional fields such as `tty`, `tty_idle_seconds`, `foreground`, `activity_state`, `activity_score`, `activity_reasons`, `file_write_count_recent`, `source_write_count_recent` and `last_file_write`.

The estimator deliberately treats SSH/TTY input as a weak signal. A recent terminal event can mark a session as `warm`, but it is capped unless it is accompanied by stronger work signals such as a source file write in a project directory or a foreground command like `gcc`, `make`, `gdb`, `valgrind`, `python`, `git`, etc. This prevents a stuck key from being counted as real work.

When terminal input remains recent for a long time without any file/process work signal, the user can be reported as `activity_state=suspicious` with reason `tty_active_without_work_signal`.

## SSH access to Distrans

Persoc sends data to Distrans with the SSH parameters from the `SSH` section:

```text
ssh -T -i /root/.ssh/ihk -p 4422 distrans@<Distrans>
```

So the machine must have:

- `/root/.ssh/ihk`, readable only by root;
- `/etc/persoc/ihk.pub`, the public key copy to authorize on the Distrans host;
- the corresponding public key authorized on the Distrans host;
- network access to the Distrans SSH port.

A minimal manual ping can be tested by running the Persoc packet code from the source tree, or by using Distrans' own test tooling. The important point is that Persoc expects a JSON response on stdout.

## Runtime dependencies

The package depends on the tools Persoc uses directly:

- `php-cli` for the daemon;
- `liblapin-utils` for `mergeconf`;
- `openssh-client` for communication with Distrans;
- `nftables` for firewall rules;
- `iproute2` for interface/IP/MAC discovery;
- `procps`, `bsdutils` and standard system tools for user/session/activity inspection;
- `systemd` for service management and `loginctl` session control.

## Logs

Persoc writes to:

```text
/var/log/persoc/persoc.log
```

It also writes service output to journald when started through systemd:

```sh
sudo journalctl -u persoc.service
```

## First production test

A safe first installation test should use a non-critical lab machine.

Recommended sequence:

1. Install the package.
2. Check `/etc/persoc/persoc.dab` and `/etc/persoc/conf.d/`.
3. Verify that `/root/.ssh/ihk` and `/etc/persoc/ihk.pub` exist.
4. Copy `/etc/persoc/ihk.pub` to the Distrans server authorization list, then verify SSH connectivity manually.
5. Check that `persoc.service` is enabled and running; if not, start it with `systemctl enable --now persoc.service`.
6. Watch `journalctl -u persoc.service -f` and `/var/log/persoc/persoc.log`.
7. Confirm that Distrans receives `persoc_log` and `log_activity` packets.
8. Test deadlist refresh before testing exam mode.
9. Test exam mode only with controlled fake/student accounts first.

## What not to do first

Do not enable exam mode on a real classroom until the following have been manually checked:

- the machine is correctly recognized by Distrans through MAC/IP;
- `LocalUser` is correct;
- `Custom` allows the required internal services;
- the Distrans answer to `is_exam` is correct;
- the expected graphical accounts are listed by `loginctl`;
- the firewall rules created by `firewall_exam(true)` match expectations.

## Hardware monitoring

Persoc sends a dedicated `report_health` packet to Distrans every 60 seconds,
including CPU counters, available RAM, local disks, uptime and Linux temperature
sensors. `Intervals.Health` defaults to 60 even with an older configuration.
The SSH round trip of the preceding report is included when known. Update
Distrans for this optional command; activity packets remain independent.
No additional sensor utility or permission is required for readable procfs/sysfs.
