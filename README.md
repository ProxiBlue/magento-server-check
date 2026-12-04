# Magento server check

A read-only script that describes a Magento 2, Mage-OS or Adobe Commerce server: its size, PHP and cache settings, the
database, Redis and search versions, background jobs, and the services the shop uses.

ProxiBlue's performance reports ask clients to run it on their live server. Some questions can only be answered there:
why the live site behaves differently from the copy we measured, and the checks we could not decide from outside.

## Is this safe to run?

I'm Lucas, and ProxiBlue is me: an independent developer. I depend on my name and my brand being known as honest, and I
can't operate without my clients understanding that I treat their security with the highest regard. That is why this
script is public, and short enough to read in a few minutes. Please read it, or have your IT read it, before you run it.

What it does, and what it does not do:

- **It only reads.** It runs `SELECT` queries on the shop's database, asks Redis for `INFO`, and asks the search server
  for its version and health. It writes nothing to the database, writes no files and never runs `bin/magento`.
- **It only talks to your own services**: the database, Redis and search server your shop is configured to use. It
  contacts nothing else and sends nothing anywhere.
- **You keep the result.** It prints its findings as JSON, on screen or into a file you choose. You read it, and you
  decide whether to send it.
- **Secrets stay out.** Passwords, keys, tokens, salts and credentials are replaced by `***`, including in cron lines.
  Internal host names, user names and paths show only as `(set)`. Payment and other integrations show only whether
  they are set, whether they look live or sandbox, and their API host.
- **One file, nothing to install.** Plain PHP. Delete it when you are done.

Check that you have the same file as this repository:

```bash
sha256sum server-check.php     # compare with SHA256SUMS here, or with the checksum shown in your report
```

## Run it

1. Copy `server-check.php` to the shop's Magento root folder (the folder with `bin/magento`).
2. Run it there as the web server's user:

   ```bash
   php server-check.php > server-check.json
   ```

   Adobe Commerce Cloud: `magento-cloud ssh -e production`, then the same command in `/app`.
3. Read `server-check.json`, send it to whoever asked for it, then delete the script and the file from the server.

## What it reports

- **Platform:** operating system, CPU cores and model, memory, container limits, disk space, web server.
- **PHP:** version, key settings (memory, OPcache, realpath cache), PHP-FPM pool settings, loaded extensions, and any
  debug extensions (Xdebug, PCOV and the like) that slow a live server down.
- **Magento:** edition and version, mode, module counts, third-party packages and their versions, cache types and
  cache, session, queue and lock settings (redacted).
- **Database:** server version and key settings, total size and largest tables, row counts of key tables, indexer modes
  and backlogs, cron history (last 24 hours, and run times over 7 days), queue backlog.
- **Configuration:** a fixed list of performance-related settings. Integrations: set or empty only.
- **Redis / Valkey:** version, memory limit and use, evictions, keys per database.
- **Search:** OpenSearch / Elasticsearch version, cluster health, index count and size.
- **Outbound hosts** named in custom and third-party code (host names only), and the crontab (redacted).

## Licence

Apache License 2.0. See `LICENSE` and `NOTICE`.

Lucas van Staden, ProxiBlue · https://www.proxiblue.com.au
