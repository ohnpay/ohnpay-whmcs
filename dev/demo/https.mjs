// Puts https in front of PHP's own server, which has none. OhnPay sends a customer
// back to https only, and takes https://localhost. Usage: node https.mjs <folder with key.pem and cert.pem>
import { readFileSync } from "node:fs";
import { request } from "node:http";
import { createServer } from "node:https";

const folder = process.argv[2];
const tls = {
  key: readFileSync(`${folder}/key.pem`),
  cert: readFileSync(`${folder}/cert.pem`),
};

createServer(tls, (incoming, outgoing) => {
  const toPhp = request(
    { host: "127.0.0.1", port: 8098, method: incoming.method, path: incoming.url, headers: incoming.headers },
    (answer) => {
      outgoing.writeHead(answer.statusCode, answer.headers);
      answer.pipe(outgoing);
    },
  );
  toPhp.on("error", () => outgoing.writeHead(502).end("PHP is not running"));
  incoming.pipe(toPhp);
}).listen(8443, "127.0.0.1", () => console.log("Open https://localhost:8443"));
