# syntax=docker/dockerfile:1.7
#
# Production image of the Vue SPA: a static build served by unprivileged nginx.
#
#   docker build -f deploy/docker/frontend.Dockerfile \
#     --build-arg VITE_REVERB_APP_KEY=<public key> -t laravel-vue/frontend:<tag> .
#
# Vite inlines VITE_* at build time. The defaults make the SPA same-origin: the API at /api and
# the websocket at /app on whatever host serves the page, which is how the Kubernetes gateway
# routes them, so one image works for every hostname. Only the Reverb key is environment
# specific (it is public: browsers send it).

FROM node:24.23.0-alpine3.25 AS build
WORKDIR /app

# No lock file is versioned: every build resolves package.json, and fails on any known
# high or critical advisory in what it installed (the SPA bundle and its build tools)
COPY vue3-frontend/package.json ./
RUN npm install --no-audit --no-fund \
    && npm audit --audit-level=high

COPY vue3-frontend/ ./

ARG VITE_API_URL=/api
ARG VITE_REVERB_APP_KEY
ARG VITE_REVERB_HOST=
ARG VITE_REVERB_PORT=
ARG VITE_REVERB_SCHEME=
ARG VITE_APP_THEMES=
ARG VITE_THEME_HOSTS=
ENV VITE_API_URL=${VITE_API_URL} \
    VITE_REVERB_APP_KEY=${VITE_REVERB_APP_KEY} \
    VITE_REVERB_HOST=${VITE_REVERB_HOST} \
    VITE_REVERB_PORT=${VITE_REVERB_PORT} \
    VITE_REVERB_SCHEME=${VITE_REVERB_SCHEME} \
    VITE_APP_THEMES=${VITE_APP_THEMES} \
    VITE_THEME_HOSTS=${VITE_THEME_HOSTS}

# Type-checks (vue-tsc) and bundles
RUN npm run build

FROM nginxinc/nginx-unprivileged:1.31.7-alpine3.24 AS runtime
COPY deploy/docker/frontend-nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist /usr/share/nginx/html
# uid 101 (nginx), listens on 8080
EXPOSE 8080
