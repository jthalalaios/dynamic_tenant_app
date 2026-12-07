# Development image of the Vue 3 SPA (Vite dev server), docker-compose.yml.
# Production builds use deploy/docker/frontend.Dockerfile (static files on unprivileged nginx).
FROM node:24.23.0-alpine3.25

# Runs as the image's unprivileged "node" user (uid 1000). node_modules is a named volume in
# compose; creating it here, owned by node, makes Docker initialise the volume with that owner.
RUN mkdir -p /app/node_modules && chown -R node:node /app
WORKDIR /app
USER node

# No lock file is versioned: npm resolves package.json here (and again when the container
# starts, writing package-lock.json into the bind-mounted project, git-ignored)
COPY --chown=node:node vue3-frontend/package.json ./
RUN npm install --no-audit --no-fund

COPY --chown=node:node vue3-frontend/ .

EXPOSE 5173

CMD ["npm", "run", "dev"]
