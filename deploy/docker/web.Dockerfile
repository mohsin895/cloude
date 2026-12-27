# NELSIS CLOUD website, customer portal and admin console (Next.js, standalone output).
# Build from the repository root:  docker build -f deploy/docker/web.Dockerfile -t nelsis/web:<tag> .
# The build renders pages that read the catalog, so NELSIS_API_URL must be reachable at build time (CI starts the API first), or pass --build-arg.
FROM node:22-alpine AS deps
WORKDIR /repo
COPY package.json package-lock.json ./
COPY packages/ui/package.json packages/ui/
COPY apps/web/package.json apps/web/
RUN npm ci --workspaces --include-workspace-root --ignore-scripts

FROM node:22-alpine AS build
WORKDIR /repo
COPY --from=deps /repo/node_modules ./node_modules
COPY package.json package-lock.json ./
COPY packages ./packages
COPY apps/web ./apps/web
ARG NELSIS_API_URL
ARG NEXT_PUBLIC_SITE_URL
ARG NEXT_PUBLIC_CDN_URL=""
ENV NELSIS_ENV=production NELSIS_STANDALONE=1 NEXT_TELEMETRY_DISABLED=1 \
    NELSIS_API_URL=$NELSIS_API_URL NEXT_PUBLIC_SITE_URL=$NEXT_PUBLIC_SITE_URL NEXT_PUBLIC_CDN_URL=$NEXT_PUBLIC_CDN_URL
RUN npm run tokens -w @nelsis/ui && npm run build -w @nelsis/web

FROM node:22-alpine AS runtime
RUN apk add --no-cache tini
WORKDIR /srv
ENV NODE_ENV=production NELSIS_ENV=production NEXT_TELEMETRY_DISABLED=1 PORT=3000 HOSTNAME=0.0.0.0
COPY --from=build --chown=node:node /repo/apps/web/.next/standalone ./
COPY --from=build --chown=node:node /repo/apps/web/.next/static ./apps/web/.next/static
COPY --from=build --chown=node:node /repo/apps/web/public ./apps/web/public
USER node
EXPOSE 3000
ENTRYPOINT ["/sbin/tini", "--"]
CMD ["node", "apps/web/server.js"]
HEALTHCHECK --interval=15s --timeout=3s --retries=5 CMD wget -qO- http://127.0.0.1:3000/ >/dev/null || exit 1
