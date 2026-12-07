# Changelog

## [2.1.0](https://github.com/idbi/blackbox/compare/v2.0.0...v2.1.0) (2026-12-07)


### Features

* add trace_id to the audit record ([5c68a1a](https://github.com/idbi/blackbox/commit/5c68a1abf9317a04a05936625951a5c68ecccdb1))

## [2.0.0](https://github.com/idbi/blackbox/compare/v1.1.0...v2.0.0) (2026-12-07)


### ⚠ BREAKING CHANGES

* the minimum supported php version is now 8.3.

### Features

* add optional OpenTelemetry tracing for requests, queries and jobs ([3509d3d](https://github.com/idbi/blackbox/commit/3509d3d141621a5e3eda11b0ad343cd3d58715f8))
* require php 8.3 or newer ([4abfe2a](https://github.com/idbi/blackbox/commit/4abfe2ab3fa8abb1cc33110522cae6c86237dd7d))


### Bug Fixes

* allow exporter-otlp versions that support php 8.1 ([4e76d6b](https://github.com/idbi/blackbox/commit/4e76d6b512b504219b1f9b9e806be65218552851))
* avoid tracing overhead without an SDK and on sync jobs ([7a9e2db](https://github.com/idbi/blackbox/commit/7a9e2db7ea700d0931f9bc6018fc8633e9aeb5bb))


### Miscellaneous Chores

* add tracing benchmarks that run in docker ([3c72648](https://github.com/idbi/blackbox/commit/3c72648df798c2f80b9b3b0726f61f791c283e83))

## [1.1.0](https://github.com/idbi/blackbox/compare/v1.0.0...v1.1.0) (2026-10-30)


### Features

* write audit records to a single blackbox.jsonl by default ([285dff8](https://github.com/idbi/blackbox/commit/285dff8a0554b5d12e56f776aae37a89ee8cbb11))


### Miscellaneous Chores

* add release-please to automate releases and changelog ([6d3eb94](https://github.com/idbi/blackbox/commit/6d3eb945a4f0bf0145f3a854e7b59ce7bd0302af))
* rename health check exclusions to "livez" and "readyz" ([e777838](https://github.com/idbi/blackbox/commit/e777838cc9554f9cd44ea492e37e763f97aed81b))
