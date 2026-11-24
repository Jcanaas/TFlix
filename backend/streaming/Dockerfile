FROM node:22-slim
RUN apt-get update && apt-get install -y --no-install-recommends iproute2 nftables ffmpeg && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts && (cd node_modules/node-datachannel && ../.bin/prebuild-install -r napi) && npm cache clean --force
COPY motor.js servidor.js almacen.js metadatos.js pasarela.js arranque.sh ./
RUN chown node:node /tmp && chmod 0755 arranque.sh
ENTRYPOINT ["./arranque.sh"]
