# macOS update metadata in Xboard

Client builds and installation instructions live in
[ElephantNetwork](https://github.com/joyefrck/ElephantNetwork).
Xboard manages published versions and returns download URLs.

## Admin API

Use the configured secure path to manage version records.

```http
POST /api/v2/{secure_path}/app-version/save
POST /api/v2/{secure_path}/app-version/publish
POST /api/v2/{secure_path}/app-version/disable
```

For macOS, save the platform `macos`, version, positive build number
(`build_number`) and HTTPS `download_url`. The default channel is `stable`.
Record the package architecture, SHA-256 checksum and size in bytes in
`arch`, `sha256` and `file_size` when available. Publish or disable a version
by its record ID.

## Client check API

```http
GET /api/v1/app/update?platform=macos&channel=stable&arch=arm64&version=1.0.0&build=1
```

The check selects published, enabled versions of active official apps.
Use `app_key` to limit results to one app. An architecture-specific request
also matches releases without an architecture. Omitting `arch` selects only
releases without an architecture.

Verify `has_update`, `force` and `latest` against the intended release.
When an update is available, check that `latest.download_url` points to
the correct package.
