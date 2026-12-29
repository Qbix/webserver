# Qbix App Installer

The SafeServer includes a built-in installer for Qbix Platform apps and plugins. It handles database provisioning, plugin management, schema migrations, and verified plugin downloads — all from the Panel UI at `/Q/panel`.

## Quick Start

1. Point the server at a Qbix app: `php qbixserver.php --app /path/to/MyApp`
2. Open `/Q/panel` in a browser and go to the **Plugins** tab.
3. If no database is configured, click **Auto-provision SQLite** to create local databases automatically.
4. Click **Install All** to run the Qbix installer and set up all declared plugins.

The server works out of the box with SQLite — no MySQL or Postgres needed for development or small deployments.

## Database Provisioning

### SQLite Fallback (Default)

When a Qbix app has no `local/db.json` and no MySQL/Postgres connection configured, the server auto-provisions SQLite databases:

- Reads `config/app.json` to find the app's declared connections.
- Scans each plugin's `config/plugin.json` for additional connections.
- Creates `local/db/` with one `.sqlite` file per connection.
- Writes `local/db.json` pointing each connection at its SQLite file.

The result is a standard Qbix `Db/connections` config:

```json
{
  "Db": {
    "connections": {
      "MyApp": {
        "dsn": "sqlite:/path/to/MyApp/local/db/myapp.sqlite",
        "prefix": "myapp_",
        "driver_options": { "3": 2 }
      }
    }
  }
}
```

This happens automatically via the Panel API (`POST /Q/api/qbix/db/provision`) or can be triggered from the Plugins tab UI.

### MySQL / Postgres

To use MySQL or Postgres instead, create `local/db.json` manually with the standard Qbix format:

```json
{
  "Db": {
    "connections": {
      "MyApp": {
        "dsn": "mysql:host=localhost;dbname=myapp",
        "username": "root",
        "password": "secret",
        "prefix": "myapp_"
      }
    }
  }
}
```

When the server detects a non-SQLite `local/db.json`, it leaves it alone.

### Branch Database Provisioning

When you create a branch (via Panel or API), the server provisions an isolated database for it:

- **SQLite apps**: copies each `.sqlite` file from `local/db/` into the branch's CoW directory. The branch gets its own independent data snapshot.
- **MySQL/Postgres apps**: follows the branch DB config in `Q.webserver.branches.db` (creates a new database, clones schema and data).
- **Override**: a branch can be pointed at a specific database via the Panel's branch DB settings.

The rule is: unless a specific database is configured for the branch, it clones whatever the trunk uses.

## Plugin Management

### Plugins Tab

The **Plugins** tab in `/Q/panel` shows a unified view of all plugins:

- **Declared**: listed in `config/app.json` → `Q.plugins`
- **Available**: found on disk in `platform/plugins/`
- **Installed**: have an entry in `local/plugins.json` with their version
- **Upgradable**: the on-disk version is newer than the installed version
- **Missing**: declared but not found on disk

Each plugin shows its version, schema version, package manager badges (npm, composer), and dependency status.

### Version Tracking

The installer tracks three version numbers per plugin:

1. **Available version**: from `config/plugin.json` → `Q.pluginInfo.{name}.version` on disk.
2. **Installed version**: from `local/plugins.json` → `Q.pluginLocal.{name}.version` (written after install).
3. **Schema version**: from the `Q_plugin` table in the database (written after schema migration).

When the available version is newer than the installed version, the plugin shows an **↑ upgrade** badge and an Upgrade button.

### Update Notifications

When you view an app in the **Apps** tab, a badge appears if any of its plugins are upgradable. Click the **⚙️ Installer** button to jump directly to the Plugins tab filtered by that app.

### Running the Installer

The installer runs the standard Qbix `scripts/Q/install.php` with various flags:

- **Install All (--all)**: installs the app and all plugins
- **--plugins**: installs/upgrades only plugins
- **--app**: installs/upgrades only the app schema
- **--composer**: runs composer install for all plugins
- **--npm**: runs npm install for all plugins

Each plugin also has individual Install/Upgrade buttons.

## Signed Manifest Downloads

Plugins can be distributed as signed manifests — JSON files that contain the download URL, SHA-256 hash, and cryptographic signatures from multiple parties.

### Manifest Format

```json
{
  "name": "Communications",
  "version": "1.2.0",
  "url": "https://github.com/Qbix/Communications/archive/refs/tags/v1.2.0.zip",
  "sha256": "a1b2c3d4e5f6...",
  "signatures": [
    {
      "signer": "alice@qbix.com",
      "sig": "base64-encoded-signature",
      "pubkey": "base64-encoded-public-key"
    },
    {
      "signer": "bob@qbix.com",
      "sig": "base64-encoded-signature",
      "pubkey": "base64-encoded-public-key"
    }
  ],
  "minSignatures": 2,
  "ocp": {
    "claimType": "software-release",
    "claimUri": "https://registry.qbix.com/claims/Communications/1.2.0"
  }
}
```

### Fields

| Field | Required | Description |
|---|---|---|
| `name` | yes | Plugin name (must match the directory name under `platform/plugins/`) |
| `version` | yes | Semantic version of the release |
| `url` | yes | HTTPS URL of the zip archive |
| `sha256` | yes | SHA-256 hash of the zip file (hex-encoded) |
| `signatures` | no | Array of signature objects |
| `signatures[].signer` | — | Identifier of the signer (email, name, or key ID) |
| `signatures[].sig` | — | Base64-encoded signature over the payload |
| `signatures[].pubkey` | — | Base64-encoded public key (DER format, without PEM headers) |
| `minSignatures` | no | Minimum number of valid signatures required (default: 1) |
| `ocp` | no | OpenClaiming Protocol metadata |
| `ocp.claimType` | — | Type of claim (e.g. `software-release`) |
| `ocp.claimUri` | — | URI of the OCP claim that vouches for this release |

### Signature Payload

The signed payload is a pipe-delimited string:

```
sha256|name|version|url
```

For example:

```
a1b2c3d4...|Communications|1.2.0|https://github.com/Qbix/Communications/archive/refs/tags/v1.2.0.zip
```

Signatures are created with `openssl dgst -sha256 -sign private.pem` and verified with `openssl_verify()` using `OPENSSL_ALGO_SHA256`.

### OCP Integration

The `ocp` field links the manifest to an OpenClaiming Protocol claim. When present, the Panel UI shows the claim type and a link to the claim URI, where users can verify the claim chain independently.

An OCP claim for a software release typically asserts:

- The signer reviewed the code at the given commit/tag.
- The zip was built from that commit without modification.
- The hash matches the zip the signer inspected.

This allows organizations to establish their own trust chains: "we install plugins only when at least 2 of our 5 reviewers have signed the manifest."

### Creating a Manifest

To create a signed manifest for a plugin release:

```bash
# 1. Build the zip
cd /path/to/Communications
git archive --format=zip --prefix=Communications/ HEAD > Communications-1.2.0.zip

# 2. Compute the hash
SHA=$(sha256sum Communications-1.2.0.zip | cut -d' ' -f1)
echo "SHA-256: $SHA"

# 3. Build the payload
PAYLOAD="$SHA|Communications|1.2.0|https://your-host.com/releases/Communications-1.2.0.zip"

# 4. Sign it (each reviewer does this with their own key)
echo -n "$PAYLOAD" | openssl dgst -sha256 -sign reviewer-private.pem | base64 -w0 > sig.b64
# Extract the public key
openssl pkey -in reviewer-private.pem -pubout | grep -v '^\-\-' | tr -d '\n' > pubkey.b64

# 5. Assemble the manifest (by the release manager)
cat > Communications.manifest.json <<EOF
{
  "name": "Communications",
  "version": "1.2.0",
  "url": "https://your-host.com/releases/Communications-1.2.0.zip",
  "sha256": "$SHA",
  "signatures": [
    { "signer": "alice@qbix.com", "sig": "$(cat alice-sig.b64)", "pubkey": "$(cat alice-pubkey.b64)" },
    { "signer": "bob@qbix.com", "sig": "$(cat bob-sig.b64)", "pubkey": "$(cat bob-pubkey.b64)" }
  ],
  "minSignatures": 2
}
EOF
```

### Installing from a Manifest

In the Panel UI (**Plugins** tab):

1. Paste the manifest URL into the "Install from signed manifest" field.
2. Click **Verify** to check signatures without downloading.
3. Click **Install** to verify, download, check the SHA-256, and extract to `platform/plugins/`.

Programmatically:

```bash
# Verify only
curl -X POST http://localhost:8080/Q/api/qbix/manifest/verify \
  -H "Content-Type: application/json" \
  -d '{"manifestUrl": "https://registry.qbix.com/manifests/Communications.json"}'

# Verify and install
curl -X POST http://localhost:8080/Q/api/qbix/manifest/install \
  -H "Content-Type: application/json" \
  -d '{"manifestUrl": "https://registry.qbix.com/manifests/Communications.json"}'
```

## API Reference

### Database

| Endpoint | Method | Description |
|---|---|---|
| `/Q/api/qbix/db/status` | POST | Get database provisioning status |
| `/Q/api/qbix/db/provision` | POST | Auto-provision SQLite databases |

### Plugins

| Endpoint | Method | Description |
|---|---|---|
| `/Q/api/qbix/plugins` | POST | List all plugins with status |
| `/Q/api/qbix/plugins/install` | POST | Install a specific plugin |
| `/Q/api/qbix/plugins/schema` | POST | View a plugin's SQL migration scripts |
| `/Q/api/qbix/installer` | POST | Run the Qbix installer with flags |

### Manifests

| Endpoint | Method | Description |
|---|---|---|
| `/Q/api/qbix/manifest/verify` | POST | Verify a manifest's signatures |
| `/Q/api/qbix/manifest/install` | POST | Verify and install from a manifest |
