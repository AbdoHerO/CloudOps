# CloudOps fixture: Node.js app (public)

A dependency-free Node.js server for the CloudOps "Node.js app" website type
(`agent/test/integration-node.sh`). `npm start` runs `node --env-file=.env server.js`; the server
listens on `PORT` on every interface (the test expects CloudOps to refuse it).

- `/` the version line, `/health` JSON, `/env` the value of `CLOUDOPS_TEST_MESSAGE`
- `POST /echo` echoes the JSON body
