#!/bin/bash
# Keycloak realm provisioning script
# Used by both dev and test docker-compose keycloak_setup services.
#
# Environment variables:
#   KC_SERVER        - Keycloak server URL (e.g., http://keycloak:8080)
#   KC_CALLBACK      - OAuth callback URL (e.g., http://localhost:8000/api/v1/auth/keycloak/callback)
#   KC_ORIGIN        - Allowed web origin (e.g., http://localhost:8000)
#   KC_CLIENT_ID     - OIDC client ID (default: synaplan-app)
#   KC_CLIENT_SECRET - OIDC client secret (default: test-oidc-secret)
#   KC_OC_*, KC_EXCHANGE_* - OpenCloud clients (defaults below)
#   KC_NC_CLIENT_ID, KC_NC_CLIENT_SECRET, KC_NC_ORIGIN - Nextcloud client
#                      (defaults: nextcloud, nextcloud-dev-secret, http://localhost:8081)
#   KC_PARTNER_FRONTEND_URL - Base address of the sign-in partner realms' issuers
#                      (default: http://host.docker.internal:8080, the dev stack)

set -e

KCADM="/opt/keycloak/bin/kcadm.sh"
CLIENT_ID="${KC_CLIENT_ID:-synaplan-app}"
CLIENT_SECRET="${KC_CLIENT_SECRET:-test-oidc-secret}"

# Helper: extract a JSON field value using grep/sed (no python3/jq in this image).
# Usage: json_field "fieldName" < json_input
json_field() {
  grep -o "\"$1\" *: *\"[^\"]*\"" | head -1 | sed 's/.*: *"\([^"]*\)".*/\1/'
}

$KCADM config credentials \
  --server "${KC_SERVER}" \
  --realm master --user admin --password admin

# --- Sign-in partners (OIDC_PARTNER_ISSUERS) ---
# Three more issuers, one realm each, for the partner journeys
# (frontend/tests/e2e/tests/oidc-partners.spec.ts):
#
#   alpha  alice, arno,                a listed partner: a button on /login
#          amy (role synaplan-partner-admin, the partner's manager role)
#   beta   bob (role administrator),   a partner reached only by its link
#          carol (demo@synaplan.com, the email of a seeded local account)
#   gamma  gina                        in no stack's OIDC_PARTNER_ISSUERS yet
#
# Each realm has a confidential client "synaplan" (secret
# test-partner-<realm>-secret) whose access tokens name it as audience. Each
# create checks first, so this block runs against a Keycloak that has them.
#
# A partner's issuer is fixed: its discovery document has to name exactly the
# configured issuer, and the backend reads that document at the issuer's own
# address. The synaplan realm advertises the HTTPS hostname (KC_HOSTNAME),
# whose self-signed certificate the backend does not trust, so these realms
# get a frontend URL on Keycloak's HTTP port: their issuer is
# ${KC_PARTNER_FRONTEND_URL}/realms/<realm>, which the backend and the browser
# both reach. The backend accepts an http issuer only in dev and test.

PARTNER_FRONTEND_URL="${KC_PARTNER_FRONTEND_URL:-http://host.docker.internal:8080}"
PARTNER_PASSWORD=testpass123
# The backends whose callbacks a partner client accepts: this stack's, and
# the dev (8000) and test (8001) defaults, so one realm serves either stack.
PARTNER_BACKENDS=("${KC_ORIGIN}" http://localhost:8000 http://localhost:8001)
# Where a sign-out returns to (FRONTEND_URL/logged-out): the Vite dev server,
# the test app, and this stack's backend.
PARTNER_FRONTENDS=(http://localhost:5173 http://localhost:8001 "${KC_ORIGIN}")

# Its arguments, each once, joined by the first argument.
join_unique() {
  local separator="$1" out="" seen=" " item
  shift
  for item in "$@"; do
    [ -z "${item}" ] && continue
    case "${seen}" in *" ${item} "*) continue ;; esac
    seen="${seen}${item} "
    out="${out:+${out}${separator}}${item}"
  done
  echo "${out}"
}

ensure_partner_realm() {
  local realm="$1" secret="$2" client_uuid backend redirects=() origins=() logouts=() frontend
  if [ -z "$($KCADM get "realms/${realm}" --fields realm 2>/dev/null | json_field realm)" ]; then
    $KCADM create realms \
      -s realm="${realm}" -s enabled=true \
      -s loginWithEmailAllowed=true \
      -s sslRequired=none
  else
    echo "Realm ${realm} exists"
  fi
  # Every run, so a changed KC_PARTNER_FRONTEND_URL reaches an existing realm.
  $KCADM update "realms/${realm}" -s "attributes.frontendUrl=${PARTNER_FRONTEND_URL}"

  for backend in "${PARTNER_BACKENDS[@]}"; do
    redirects+=("\"${backend}/api/v1/auth/partner/${realm}/callback\"")
    origins+=("\"${backend}\"")
  done
  for frontend in "${PARTNER_FRONTENDS[@]}"; do
    logouts+=("${frontend}/*")
  done

  client_uuid=$($KCADM get "clients?clientId=synaplan" -r "${realm}" --fields id | json_field id)
  if [ -n "${client_uuid}" ]; then
    echo "Client synaplan exists in realm ${realm}"
  else
    # The offline_access scope stays among the client's optional scopes and
    # the role among the realm's default roles (Keycloak's defaults), so the
    # backend's default scopes, which ask for a refresh token, are granted.
    $KCADM create clients -r "${realm}" \
      -s clientId=synaplan \
      -s enabled=true \
      -s publicClient=false \
      -s secret="${secret}" \
      -s standardFlowEnabled=true \
      -s directAccessGrantsEnabled=true \
      -s "redirectUris=[$(join_unique , "${redirects[@]}")]" \
      -s "webOrigins=[$(join_unique , "${origins[@]}")]" \
      -s 'attributes={"pkce.code.challenge.method":"S256","post.logout.redirect.uris":"'"$(join_unique '##' "${logouts[@]}")"'"}'

    client_uuid=$($KCADM get "clients?clientId=synaplan" -r "${realm}" --fields id | json_field id)
    if [ -z "${client_uuid}" ]; then
      echo "ERROR: Could not resolve the synaplan client of realm ${realm}" >&2
      exit 1
    fi
  fi

  # Checked on every run, so a run that stopped between the client and its
  # mapper is completed by the next one.
  if $KCADM get "clients/${client_uuid}/protocol-mappers/models" -r "${realm}" --fields name | grep -q '"synaplan-audience"'; then
    echo "Audience mapper exists in realm ${realm}"
    return
  fi

  # Same rationale as the synaplan-app mapper below: without an audience of
  # its own, a partner's token has to name the client (aud=synaplan).
  $KCADM create "clients/${client_uuid}/protocol-mappers/models" -r "${realm}" \
    -s name=synaplan-audience \
    -s protocol=openid-connect \
    -s protocolMapper=oidc-audience-mapper \
    -s 'config."included.client.audience"=synaplan' \
    -s 'config."access.token.claim"=true' \
    -s 'config."id.token.claim"=false' \
    -s 'config."introspection.token.claim"=true'
}

# The password is set on every run, so a run that stopped between creating
# the user and setting its password is repaired by the next one.
ensure_partner_user() {
  local realm="$1" username="$2" email="$3" first="$4" last="$5"
  if [ -n "$($KCADM get users -r "${realm}" -q username="${username}" -q exact=true --fields id | json_field id)" ]; then
    echo "User ${username} exists in realm ${realm}"
  else
    $KCADM create users -r "${realm}" \
      -s username="${username}" \
      -s email="${email}" \
      -s emailVerified=true \
      -s enabled=true \
      -s firstName="${first}" \
      -s lastName="${last}"
  fi
  $KCADM set-password -r "${realm}" --username "${username}" --new-password "${PARTNER_PASSWORD}"
}

ensure_partner_realm alpha test-partner-alpha-secret
ensure_partner_realm beta test-partner-beta-secret
ensure_partner_realm gamma test-partner-gamma-secret

ensure_partner_user alpha alice alice@alpha.example Alice Alpha
ensure_partner_user beta bob bob@beta.example Bob Beta
ensure_partner_user beta carol demo@synaplan.com Carol Beta
ensure_partner_user gamma gina gina@gamma.example Gina Gamma

# A partner's roles never make an administrator; bob proves it.
if [ -z "$($KCADM get roles/administrator -r beta --fields name 2>/dev/null | json_field name)" ]; then
  $KCADM create roles -r beta -s name=administrator
fi
$KCADM add-roles -r beta --uusername bob --rolename administrator

# alpha names a manager role (managerRole in OIDC_PARTNER_ISSUERS): amy holds
# it and sees alpha's customers, alice and arno do not.
ensure_partner_user alpha amy amy@alpha.example Amy Alpha
ensure_partner_user alpha arno arno@alpha.example Arno Alpha
if [ -z "$($KCADM get roles/synaplan-partner-admin -r alpha --fields name 2>/dev/null | json_field name)" ]; then
  $KCADM create roles -r alpha -s name=synaplan-partner-admin
fi
$KCADM add-roles -r alpha --uusername amy --rolename synaplan-partner-admin

echo "Sign-in partner realms provisioned"
echo "  Issuers: ${PARTNER_FRONTEND_URL}/realms/{alpha,beta,gamma} (client synaplan)"
echo "  Users: alice, amy and arno (alpha), bob and carol (beta), gina (gamma)"

# What the main provider's sign-in needs from realm synaplan and lacks, one
# item a line; nothing when it has all of it: the client, an audience mapper
# on it, and the E2E user testuser with the realm role administrator.
main_realm_gaps() {
  local client_uuid
  client_uuid=$($KCADM get "clients?clientId=${CLIENT_ID}" -r synaplan --fields id | json_field id)
  if [ -z "${client_uuid}" ]; then
    echo "client ${CLIENT_ID}"
  elif ! $KCADM get "clients/${client_uuid}/protocol-mappers/models" -r synaplan --fields protocolMapper | grep -q '"oidc-audience-mapper"'; then
    echo "an audience mapper on client ${CLIENT_ID}"
  fi
  if ! $KCADM get-roles -r synaplan --uusername testuser 2>/dev/null | grep -q '"administrator"'; then
    echo "user testuser with the realm role administrator"
  fi
}

# The rest of this script creates the synaplan realm without checking first,
# so it runs only against a Keycloak without that realm: a new container (dev
# and test keep Keycloak's data in the container, not in a volume). Run again,
# for example to add the partner realms above, it stops here, once the realm
# has what the main provider's sign-in needs. A realm an earlier run left
# half made stops the script with an error instead of a success.
if [ -n "$($KCADM get realms/synaplan --fields realm 2>/dev/null | json_field realm)" ]; then
  GAPS=$(main_realm_gaps)
  if [ -n "${GAPS}" ]; then
    echo "ERROR: Realm synaplan exists, but an earlier run stopped before it was complete. It lacks:" >&2
    echo "${GAPS}" | sed 's/^/  - /' >&2
    echo "Delete the realm (kcadm.sh delete realms/synaplan) or recreate the Keycloak container, then run this script again." >&2
    exit 1
  fi
  echo "Realm synaplan exists and has its client, audience mapper and testuser; it is left as it is"
  echo "Keycloak provisioning complete"
  exit 0
fi

$KCADM create realms \
  -s realm=synaplan -s enabled=true \
  -s loginWithEmailAllowed=true

$KCADM create clients -r synaplan \
  -s clientId="${CLIENT_ID}" \
  -s enabled=true \
  -s publicClient=false \
  -s secret="${CLIENT_SECRET}" \
  -s standardFlowEnabled=true \
  -s directAccessGrantsEnabled=true \
  -s "redirectUris=[\"${KC_CALLBACK}\"]" \
  -s "webOrigins=[\"${KC_ORIGIN}\"]" \
  -s 'attributes={"pkce.code.challenge.method":"S256","post.logout.redirect.uris":"'"${KC_ORIGIN}"'/*"}'

# Resolve the synaplan-app client's internal UUID once and reuse it
# below for the audience mapper and the token-exchange permissions.
SYNAPLAN_CLIENT_UUID=$($KCADM get "clients?clientId=${CLIENT_ID}" -r synaplan --fields id | json_field id)

if [ -z "${SYNAPLAN_CLIENT_UUID}" ]; then
  echo "ERROR: Could not resolve synaplan client UUID (clientId=${CLIENT_ID})" >&2
  exit 1
fi

# Hardcoded audience mapper so every token issued for this client (ROPC,
# auth-code flow, etc.) carries aud=${CLIENT_ID}. JwtValidator validates
# aud strictly against OIDC_CLIENT_ID and there's no azp fallback, so
# without this mapper any direct grant produces aud=account and Synaplan
# rejects the token. Token exchange works around this with its own
# audience parameter, but direct grants (E2E test fixtures, ROPC-based
# integrations) need the client itself to advertise the audience.
$KCADM create "clients/${SYNAPLAN_CLIENT_UUID}/protocol-mappers/models" -r synaplan \
  -s name=synaplan-app-audience \
  -s protocol=openid-connect \
  -s protocolMapper=oidc-audience-mapper \
  -s 'config."included.client.audience"='"${CLIENT_ID}" \
  -s 'config."access.token.claim"=true' \
  -s 'config."id.token.claim"=false' \
  -s 'config."introspection.token.claim"=true'

$KCADM create users -r synaplan \
  -s username=testuser \
  -s email=testuser@synaplan.com \
  -s emailVerified=true \
  -s enabled=true \
  -s firstName=Test \
  -s lastName=User

$KCADM set-password -r synaplan \
  --username testuser --new-password testpass123

# Create "administrator" realm role and assign to test user
# This exercises the configurable OIDC_ADMIN_ROLES flow in E2E tests
$KCADM create roles -r synaplan -s name=administrator
$KCADM add-roles -r synaplan --uusername testuser --rolename administrator

# Logins for people working on the stack, so testuser stays reserved for the
# E2E tests: an administrator and a regular user. Their emails must differ
# from the local fixture accounts (admin@synaplan.com, demo@synaplan.com),
# because an OIDC login is rejected for an email that already belongs to a
# password account.
$KCADM create users -r synaplan \
  -s username=admin \
  -s email=oidc-admin@synaplan.com \
  -s emailVerified=true \
  -s enabled=true \
  -s firstName=Admin \
  -s lastName=User

$KCADM set-password -r synaplan \
  --username admin --new-password admin

$KCADM add-roles -r synaplan --uusername admin --rolename administrator

$KCADM create users -r synaplan \
  -s username=demo \
  -s email=oidc-demo@synaplan.com \
  -s emailVerified=true \
  -s enabled=true \
  -s firstName=Demo \
  -s lastName=User

$KCADM set-password -r synaplan \
  --username demo --new-password demo

# --- OpenCloud integration clients (for synaplan-opencloud) ---
# These are created here pragmatically so both Synaplan and OpenCloud
# share the same Keycloak realm without maintaining separate setups.
# Requires Keycloak to run with: KC_FEATURES=token-exchange:v1,admin-fine-grained-authz:v1

OC_CLIENT_ID="${KC_OC_CLIENT_ID:-opencloud}"
OC_CALLBACK="${KC_OC_CALLBACK:-https://host.docker.internal:9200/oidc-callback.html}"
OC_ORIGIN="${KC_OC_ORIGIN:-https://host.docker.internal:9200}"
OC_DEV_ORIGIN="${KC_OC_DEV_ORIGIN:-https://host.docker.internal:9201}"
# The synaplan-opencloud extension's own development server (fixed port), where
# its consent callback page is served from during development.
OC_EXTENSION_DEV_ORIGIN="${KC_OC_EXTENSION_DEV_ORIGIN:-https://host.docker.internal:9210}"
EXCHANGE_CLIENT_ID="${KC_EXCHANGE_CLIENT_ID:-synaplan-opencloud}"
EXCHANGE_CLIENT_SECRET="${KC_EXCHANGE_CLIENT_SECRET:-synaplan-opencloud-secret}"

# Public OIDC client for OpenCloud (users authenticate via this client)
$KCADM create clients -r synaplan \
  -s clientId="${OC_CLIENT_ID}" \
  -s enabled=true \
  -s publicClient=true \
  -s standardFlowEnabled=true \
  -s directAccessGrantsEnabled=true \
  -s "redirectUris=[\"${OC_CALLBACK}\",\"${OC_ORIGIN}/*\",\"${OC_DEV_ORIGIN}/*\"]" \
  -s "webOrigins=[\"${OC_ORIGIN}\",\"${OC_DEV_ORIGIN}\"]" \
  -s 'attributes={"pkce.code.challenge.method":"S256","post.logout.redirect.uris":"'"${OC_ORIGIN}/*+${OC_DEV_ORIGIN}/*"'"}'

# Hardcoded audience mapper for the opencloud client — same rationale as
# the synaplan-app one above. Tokens minted for this client now carry
# aud=${OC_CLIENT_ID} instead of relying on aud=account from the default
# Audience Resolve mapper. Token exchange continues to work because the
# source token's aud is irrelevant — the target token's audience is set
# explicitly via the audience parameter on the exchange grant.
OC_CLIENT_UUID=$($KCADM get "clients?clientId=${OC_CLIENT_ID}" -r synaplan --fields id | json_field id)

if [ -z "${OC_CLIENT_UUID}" ]; then
  echo "ERROR: Could not resolve opencloud client UUID (clientId=${OC_CLIENT_ID})" >&2
  exit 1
fi

$KCADM create "clients/${OC_CLIENT_UUID}/protocol-mappers/models" -r synaplan \
  -s name=opencloud-audience \
  -s protocol=openid-connect \
  -s protocolMapper=oidc-audience-mapper \
  -s 'config."included.client.audience"='"${OC_CLIENT_ID}" \
  -s 'config."access.token.claim"=true' \
  -s 'config."id.token.claim"=false' \
  -s 'config."introspection.token.claim"=true'

# Confidential client for the synaplan-opencloud backend (token exchange)
$KCADM create clients -r synaplan \
  -s clientId="${EXCHANGE_CLIENT_ID}" \
  -s enabled=true \
  -s publicClient=false \
  -s secret="${EXCHANGE_CLIENT_SECRET}" \
  -s standardFlowEnabled=true \
  -s directAccessGrantsEnabled=false \
  -s serviceAccountsEnabled=false \
  -s "redirectUris=[\"${OC_ORIGIN}/*\",\"${OC_DEV_ORIGIN}/*\",\"${OC_EXTENSION_DEV_ORIGIN}/*\"]" \
  -s "webOrigins=[\"${OC_ORIGIN}\",\"${OC_DEV_ORIGIN}\",\"${OC_EXTENSION_DEV_ORIGIN}\"]" \
  -s 'attributes={"pkce.code.challenge.method":"S256"}'

# Configure token exchange permissions using kcadm.sh.
# (SYNAPLAN_CLIENT_UUID was resolved earlier when creating the audience mapper.)

# Enable fine-grained permissions on the synaplan-app client.
$KCADM update "clients/${SYNAPLAN_CLIENT_UUID}/management/permissions" -r synaplan \
  -s enabled=true

EXCHANGE_CLIENT_UUID=$($KCADM get "clients?clientId=${EXCHANGE_CLIENT_ID}" -r synaplan --fields id | json_field id)
REALM_MGMT_UUID=$($KCADM get "clients?clientId=realm-management" -r synaplan --fields id | json_field id)

if [ -z "${EXCHANGE_CLIENT_UUID}" ] || [ -z "${REALM_MGMT_UUID}" ]; then
  echo "ERROR: Could not resolve exchange client (${EXCHANGE_CLIENT_ID}) or realm-management UUID" >&2
  exit 1
fi

$KCADM create "clients/${REALM_MGMT_UUID}/authz/resource-server/policy/client" -r synaplan \
  -s name=synaplan-opencloud-exchange-policy \
  -s "description=Allow synaplan-opencloud to perform token exchange" \
  -s "clients=[\"${EXCHANGE_CLIENT_UUID}\"]" \
  -s logic=POSITIVE 2>/dev/null && echo "Created token exchange policy" || echo "Policy already exists"

POLICY_UUID=$($KCADM get "clients/${REALM_MGMT_UUID}/authz/resource-server/policy?name=synaplan-opencloud-exchange-policy" -r synaplan --fields id | json_field id)
PERM_NAME="token-exchange.permission.client.${SYNAPLAN_CLIENT_UUID}"
TOKEN_EXCHANGE_PERM=$($KCADM get "clients/${REALM_MGMT_UUID}/authz/resource-server/permission?name=${PERM_NAME}" -r synaplan --fields id | json_field id)

if [ -z "${TOKEN_EXCHANGE_PERM}" ] || [ -z "${POLICY_UUID}" ]; then
  echo "ERROR: Could not resolve token-exchange permission or policy (PERM=${TOKEN_EXCHANGE_PERM}, POLICY=${POLICY_UUID})" >&2
  exit 1
fi

$KCADM update "clients/${REALM_MGMT_UUID}/authz/resource-server/permission/scope/${TOKEN_EXCHANGE_PERM}" -r synaplan \
  -s "name=${PERM_NAME}" \
  -s decisionStrategy=AFFIRMATIVE \
  -s "policies=[\"${POLICY_UUID}\"]"

echo "Token exchange permission configured for ${EXCHANGE_CLIENT_ID} -> ${CLIENT_ID}"

# The synaplan-opencloud service also exchanges a person's token for the
# opencloud client, to call OpenCloud as that person while they are away.
$KCADM update "clients/${OC_CLIENT_UUID}/management/permissions" -r synaplan \
  -s enabled=true

OC_PERM_NAME="token-exchange.permission.client.${OC_CLIENT_UUID}"
OC_EXCHANGE_PERM=$($KCADM get "clients/${REALM_MGMT_UUID}/authz/resource-server/permission?name=${OC_PERM_NAME}" -r synaplan --fields id | json_field id)

if [ -z "${OC_EXCHANGE_PERM}" ]; then
  echo "ERROR: Could not resolve token-exchange permission for ${OC_CLIENT_ID}" >&2
  exit 1
fi

$KCADM update "clients/${REALM_MGMT_UUID}/authz/resource-server/permission/scope/${OC_EXCHANGE_PERM}" -r synaplan \
  -s "name=${OC_PERM_NAME}" \
  -s decisionStrategy=AFFIRMATIVE \
  -s "policies=[\"${POLICY_UUID}\"]"

echo "Token exchange permission configured for ${EXCHANGE_CLIENT_ID} -> ${OC_CLIENT_ID}"

echo "OpenCloud integration clients provisioned"
echo "  OpenCloud client: ${OC_CLIENT_ID}"
echo "  Token exchange client: ${EXCHANGE_CLIENT_ID}"

# --- OpenCloud's MCP server (PLATFORM_LINKS_OIDC_CLOUD_MCP_URL) ---
# Synaplan sends the server the token of the person who is signed in. The
# server takes a token that names its client (opencloud-mcp) as audience, and
# exchanges it for a token for OpenCloud with that client (standard token
# exchange v2, RFC 8693).
#
# Strict on purpose, like a production realm: no audience mappers, and no
# client that sees every role of a person (fullScopeAllowed off). Who may use
# what is a role, and a client sees a role only through a client scope that
# the role's owner defines next to its own client:
#
#   opencloud/user      the person may use OpenCloud; client scope "opencloud"
#   opencloud-mcp/user  the person may use the MCP server; client scope
#                       "opencloud-mcp"
#
# Keycloak's Audience Resolve (client scope roles) names a client in a token
# when the token carries a role of it. So Synaplan's tokens name opencloud-mcp
# (Synaplan has the scope opencloud-mcp), and the exchanged token names
# opencloud (opencloud-mcp has the scope opencloud). A person without
# opencloud-mcp/user gets a token without it, and Keycloak refuses the
# exchange ("Client is not within the token audience"). OpenCloud takes only
# tokens for itself (PROXY_OIDC_AUDIENCES in docker-compose.yml).
#
# Every person of this dev realm gets both roles (default roles). In a real
# realm a group carries them.
#
# opencloud-mcp then runs with:
#   OPENCLOUD_MCP_OIDC_CLIENT_ID=opencloud-mcp
#   OPENCLOUD_MCP_OIDC_CLIENT_SECRET=<KC_OC_MCP_CLIENT_SECRET>
#   OPENCLOUD_MCP_OIDC_EXCHANGE_AUDIENCE=opencloud
#   OPENCLOUD_MCP_OIDC_EXCHANGE_SCOPE="openid profile email"
# The scope matters: without openid in the exchanged token Keycloak's userinfo
# endpoint answers 403, and OpenCloud's proxy, which asks there who a token
# belongs to, refuses the sign-in.

OC_MCP_CLIENT_ID="${KC_OC_MCP_CLIENT_ID:-opencloud-mcp}"
OC_MCP_CLIENT_SECRET="${KC_OC_MCP_CLIENT_SECRET:-opencloud-mcp-secret}"

# A client role "user" of a client, a client scope of the same name that
# carries it, and the role among the realm's default roles. Prints the scope's
# id.
role_scope() {
  local client_uuid="$1" name="$2" role_id scope_id
  $KCADM create "clients/${client_uuid}/roles" -r synaplan -s name=user >/dev/null
  role_id=$($KCADM get "clients/${client_uuid}/roles/user" -r synaplan --fields id | json_field id)
  scope_id=$($KCADM create client-scopes -r synaplan -i \
    -s name="${name}" \
    -s protocol=openid-connect \
    -s "description=The role ${name}/user, which names ${name} as audience" \
    -s 'attributes={"include.in.token.scope":"false","display.on.consent.screen":"false"}')
  $KCADM create "client-scopes/${scope_id}/scope-mappings/clients/${client_uuid}" -r synaplan \
    -b "[{\"id\":\"${role_id}\",\"name\":\"user\"}]" >/dev/null
  $KCADM add-roles -r synaplan --rname default-roles-synaplan --cid "${client_uuid}" --rolename user >/dev/null
  echo "${scope_id}"
}

if [ -z "$($KCADM get "clients?clientId=${OC_MCP_CLIENT_ID}" -r synaplan --fields id | json_field id)" ]; then
  # Nobody signs in at this client; it only exchanges tokens.
  $KCADM create clients -r synaplan \
    -s clientId="${OC_MCP_CLIENT_ID}" \
    -s enabled=true \
    -s publicClient=false \
    -s secret="${OC_MCP_CLIENT_SECRET}" \
    -s standardFlowEnabled=false \
    -s directAccessGrantsEnabled=false \
    -s serviceAccountsEnabled=false \
    -s fullScopeAllowed=false \
    -s 'attributes={"standard.token.exchange.enabled":"true"}'

  OC_MCP_CLIENT_UUID=$($KCADM get "clients?clientId=${OC_MCP_CLIENT_ID}" -r synaplan --fields id | json_field id)

  OC_SCOPE_ID=$(role_scope "${OC_CLIENT_UUID}" "${OC_CLIENT_ID}")
  OC_MCP_SCOPE_ID=$(role_scope "${OC_MCP_CLIENT_UUID}" "${OC_MCP_CLIENT_ID}")

  # The exchanged token is built from this client's scopes: with "opencloud"
  # it carries the role, and so OpenCloud as its audience.
  $KCADM update "clients/${OC_MCP_CLIENT_UUID}/default-client-scopes/${OC_SCOPE_ID}" -r synaplan

  # OpenCloud's own client sees only its own roles; its tokens name it through
  # the mapper above.
  $KCADM update "clients/${OC_CLIENT_UUID}" -r synaplan -s fullScopeAllowed=false

  # Synaplan's client: the scope of the MCP server, and the realm roles
  # Synaplan reads (OIDC_ADMIN_ROLES) or needs for a refresh token
  # (offline_access in OIDC_SCOPES).
  $KCADM update "clients/${SYNAPLAN_CLIENT_UUID}/default-client-scopes/${OC_MCP_SCOPE_ID}" -r synaplan
  for role in administrator offline_access; do
    ROLE_ID=$($KCADM get "roles/${role}" -r synaplan --fields id | json_field id)
    $KCADM create "clients/${SYNAPLAN_CLIENT_UUID}/scope-mappings/realm" -r synaplan \
      -b "[{\"id\":\"${ROLE_ID}\",\"name\":\"${role}\"}]"
  done
  $KCADM update "clients/${SYNAPLAN_CLIENT_UUID}" -r synaplan -s fullScopeAllowed=false
fi

echo "OpenCloud MCP server provisioned"
echo "  Token exchange client: ${OC_MCP_CLIENT_ID}"
echo "  Client scopes: ${OC_CLIENT_ID}, ${OC_MCP_CLIENT_ID} (roles ${OC_CLIENT_ID}/user, ${OC_MCP_CLIENT_ID}/user for everyone)"

# --- Cloud apps (cloud file sharing plan, E-3) ---
# The people the cloud journeys use, the same in every cloud, and the client
# Nextcloud's user_oidc app signs people in with. Each create checks first, so
# this block can run against a realm that already has them.

NC_CLIENT_ID="${KC_NC_CLIENT_ID:-nextcloud}"
NC_CLIENT_SECRET="${KC_NC_CLIENT_SECRET:-nextcloud-dev-secret}"
NC_ORIGIN="${KC_NC_ORIGIN:-http://localhost:8081}"

ensure_user() {
  local username="$1" email="$2" first="$3" last="$4" password="$5"
  if [ -n "$($KCADM get users -r synaplan -q username="${username}" -q exact=true --fields id | json_field id)" ]; then
    echo "User ${username} exists"
    return
  fi
  $KCADM create users -r synaplan \
    -s username="${username}" \
    -s email="${email}" \
    -s emailVerified=true \
    -s enabled=true \
    -s firstName="${first}" \
    -s lastName="${last}"
  $KCADM set-password -r synaplan --username "${username}" --new-password "${password}"
}

ensure_user ada ada@example.org Ada Example ada-dev-pass
ensure_user bob bob@example.org Bob Example bob-dev-pass

NC_CLIENT_UUID=$($KCADM get "clients?clientId=${NC_CLIENT_ID}" -r synaplan --fields id | json_field id)
if [ -z "${NC_CLIENT_UUID}" ]; then
  $KCADM create clients -r synaplan \
    -s clientId="${NC_CLIENT_ID}" \
    -s enabled=true \
    -s publicClient=false \
    -s secret="${NC_CLIENT_SECRET}" \
    -s standardFlowEnabled=true \
    -s directAccessGrantsEnabled=false \
    -s "redirectUris=[\"${NC_ORIGIN}/apps/user_oidc/code\",\"${NC_ORIGIN}/index.php/apps/user_oidc/code\"]" \
    -s "webOrigins=[\"${NC_ORIGIN}\"]" \
    -s 'attributes={"post.logout.redirect.uris":"'"${NC_ORIGIN}"'/*"}'
  NC_CLIENT_UUID=$($KCADM get "clients?clientId=${NC_CLIENT_ID}" -r synaplan --fields id | json_field id)
  # Same rationale as the synaplan-app mapper: tokens carry aud=${NC_CLIENT_ID}.
  $KCADM create "clients/${NC_CLIENT_UUID}/protocol-mappers/models" -r synaplan \
    -s name=nextcloud-audience \
    -s protocol=openid-connect \
    -s protocolMapper=oidc-audience-mapper \
    -s 'config."included.client.audience"='"${NC_CLIENT_ID}" \
    -s 'config."access.token.claim"=true' \
    -s 'config."id.token.claim"=false' \
    -s 'config."introspection.token.claim"=true'
else
  echo "Client ${NC_CLIENT_ID} exists"
fi

echo "Cloud apps provisioned"
echo "  Users: ada, bob"
echo "  Nextcloud client: ${NC_CLIENT_ID} (redirect ${NC_ORIGIN}/apps/user_oidc/code)"

echo "Keycloak provisioning complete"
