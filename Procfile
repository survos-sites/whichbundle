# Dokku's Procfile support overrides the Dockerfile's CMD per process type
# (even under the dockerfile builder), so this must match what the image can
# actually run -- not the old herokuish/nginx+fpm command.
web: frankenphp run --config /etc/caddy/Caddyfile
# Always-on workers, replacing the old app.json `cron` entries (a live consumer
# beats polling every 2-5min). Declared here, but SCALED OUTSIDE THE DEPLOY:
#   dokku ps:scale <app> elastic=1 bundle-load=1 bundle-extract=1 bundle-embed=1   |   logs: dokku logs <app> -p elastic -t
#
# The queues are Doctrine transports in the app's own PostgreSQL database
# (messenger_messages), declared by workflow-messenger-bundle and elastic-bundle:
# there is no broker to provision or to be unreachable.
#
# Scaling outside the deploy is deliberate. Dokku healthchecks every scaled process
# type, and these have no healthcheck of their own, so they are judged on "did the
# container stay up". Scaled during the deploy, a worker that exits early would fail
# the release of a web app that was perfectly healthy. Scaled outside it, the same
# breakage degrades background processing and leaves deploys alone. The app.json predeploy runs
# `mess:stop` so the running consumers retire and pick up the new release instead of
# holding the old code.
#
# WARNING -- these need `dokku ps:set <app> restart-policy unless-stopped`.
# `messenger:consume --time-limit` exits 0 when the limit is reached (verified: it
# returns Command::SUCCESS, not a failure), and docker's `on-failure` policy -- the
# dokku default, and what this app is currently set to -- does NOT restart a
# container that exited 0. So under on-failure every worker here dies for good one
# hour after deploy and never returns. zm and ssai are both in that state right now:
# every consumer `exited`, only web running, queues silently growing.
# The elastic worker drains ReindexDocuments/RemoveDocuments from the postFlush
# listener. Without it those messages queue forever and the index silently drifts
# from the database -- searches keep working, they just return stale documents.
elastic: php -d memory_limit=512M bin/console messenger:consume elastic --time-limit=3600 --memory-limit=256M
# One worker for the package pipeline (see docs/scheduler.md). Receivers are polled in
# the order given: the packagist schedule's tick first, then docs, then load. With
# --concurrency the parent fetches and up to 32 child processes handle messages in
# parallel (Symfony 8.2, needs amphp/parallel). The process type keeps its old name
# so existing `ps:scale bundle-load=1` settings still apply.
bundle-load: php -d memory_limit=512M bin/console messenger:consume scheduler_packagist bundle.fetch.docs bundle.load --concurrency=32 --time-limit=3600 --memory-limit=256M
# Each stored document (README, AGENTS) is read by its own queued transition after
# fetch_docs; without this worker bundle.extract only grows.
bundle-extract: php -d memory_limit=512M bin/console messenger:consume bundle.extract --time-limit=3600 --memory-limit=256M
# README embeddings use OPENAI_API_KEY and PACKAGE_EMBED_MODEL. Keep this worker serial.
bundle-embed: php -d memory_limit=512M bin/console messenger:consume bundle.embed --time-limit=3600 --memory-limit=256M
