FROM node:22-alpine

WORKDIR /app
COPY openflow-sdk.ts /app/openflow-sdk.ts
COPY template-service/server.ts /app/template-service/server.ts
COPY template-service/package.json /app/template-service/package.json

ENV PORT=8720
EXPOSE 8720

CMD ["node", "/app/template-service/server.ts"]
