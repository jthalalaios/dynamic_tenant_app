#!/usr/bin/env bash
# Whole stack on a local kind cluster, behind Envoy Gateway, on http://localhost:8088
#   deploy/k8s/scripts/kind-up.sh            create / update
#   kind delete cluster --name workspace     tear down
# Requires docker, kind (>= 0.24, for NetworkPolicy enforcement) and kubectl.
set -euo pipefail

CLUSTER=${CLUSTER:-workspace}
ENVOY_GATEWAY_VERSION=${ENVOY_GATEWAY_VERSION:-v1.10.0}
LOCAL_PORT=${LOCAL_PORT:-8088}
ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
K8S="$ROOT/deploy/k8s"
# Public Reverb key: the same value as REVERB_APP_KEY in overlays/local/kustomization.yaml
REVERB_APP_KEY=$(sed -n 's/^ *- REVERB_APP_KEY=//p' "$K8S/overlays/local/kustomization.yaml")

log() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }

log "kind cluster '$CLUSTER'"
kind get clusters | grep -qx "$CLUSTER" || kind create cluster --name "$CLUSTER" --wait 120s
kubectl config use-context "kind-$CLUSTER" > /dev/null

log "Envoy Gateway $ENVOY_GATEWAY_VERSION (Gateway API CRDs included)"
kubectl apply --server-side --force-conflicts -f "https://github.com/envoyproxy/gateway/releases/download/${ENVOY_GATEWAY_VERSION}/install.yaml" > /dev/null
kubectl -n envoy-gateway-system wait --for=condition=Available deployment/envoy-gateway --timeout=300s
kubectl apply -f - <<'EOF'
apiVersion: gateway.networking.k8s.io/v1
kind: GatewayClass
metadata:
  name: eg
spec:
  controllerName: gateway.envoyproxy.io/gatewayclass-controller
EOF

log "Images"
docker build -f "$ROOT/deploy/docker/app.Dockerfile" -t laravel-vue/app:local "$ROOT"
docker build -f "$ROOT/deploy/docker/frontend.Dockerfile" --build-arg "VITE_REVERB_APP_KEY=$REVERB_APP_KEY" -t laravel-vue/frontend:local "$ROOT"
kind load docker-image --name "$CLUSTER" laravel-vue/app:local laravel-vue/frontend:local

log "Secrets + manifests"
"$K8S/scripts/generate-secrets.sh" local
kubectl apply -k "$K8S/overlays/local"
# New image content under the same tag: restart so pods pick it up
kubectl -n workspace rollout restart deployment > /dev/null

log "Waiting for rollouts"
kubectl -n workspace rollout status statefulset/postgres --timeout=300s
kubectl -n workspace rollout status statefulset/redis --timeout=300s
for d in api reverb worker scheduler frontend; do
  kubectl -n workspace rollout status "deployment/$d" --timeout=600s
done
kubectl -n workspace wait --for=condition=Programmed gateway/workspace --timeout=300s

ENVOY_SVC=$(kubectl -n envoy-gateway-system get svc \
  -l gateway.envoyproxy.io/owning-gateway-namespace=workspace,gateway.envoyproxy.io/owning-gateway-name=workspace \
  -o jsonpath='{.items[0].metadata.name}')
log "Ready. Open the gateway with:"
echo "  kubectl -n envoy-gateway-system port-forward svc/$ENVOY_SVC $LOCAL_PORT:80"
echo "  → http://localhost:$LOCAL_PORT   (admin@clinic.test / password)"
echo "  100k members: kubectl -n workspace exec deploy/api -c php -- php artisan users:bulk-seed 100000"
