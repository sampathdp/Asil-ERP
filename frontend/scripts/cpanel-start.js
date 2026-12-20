// Passenger entry point for cPanel "Setup Node.js App" (startup file: start.js).
// The Next.js standalone bundle lives in ./app because cPanel reserves ./node_modules.
const path = require("node:path");

const appDir = path.join(__dirname, "app");
process.chdir(appDir);

process.env.NODE_ENV = "production";
// Passenger supplies PORT; bind loopback only is not possible under Passenger, so keep its value.
process.env.HOSTNAME = process.env.HOSTNAME || "0.0.0.0";

require(path.join(appDir, "server.js"));
