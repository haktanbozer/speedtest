/*
  LibreSpeed - Modernized Main Controller
  Based on LibreSpeed by Federico Dossena (GNU LGPLv3 License)
*/

function Speedtest() {
  this._serverList = [];
  this._selectedServer = null;
  this._settings = {};
  this._state = 0; // 0=settings, 1=adding servers, 2=server selected, 3=running, 4=done
  this.worker = null;
  this.updater = null;
  this._activeRun = null;
  this._selectServerCalled = false;
}

Speedtest.prototype = {
  constructor: Speedtest,

  getState: function () {
    return this._state;
  },

  setParameter: function (parameter, value) {
    if (this._state === 3) {
      throw new Error("Cannot change test settings while the test is running");
    }
    this._settings[parameter] = value;
    if (parameter === "telemetry_extra") {
      this._originalExtra = this._settings.telemetry_extra;
    }
  },

  _checkServerDefinition: function (server) {
    if (!server || typeof server !== "object") {
      throw new Error("Invalid server definition");
    }
    if (typeof server.name !== "string") {
      throw new Error("Name string missing from server definition (name)");
    }
    if (typeof server.server !== "string") {
      throw new Error("Server address string missing from server definition (server)");
    }
    if (server.server.charAt(server.server.length - 1) !== "/") {
      server.server += "/";
    }
    if (server.server.indexOf("//") === 0) {
      server.server = location.protocol + server.server;
    }
    if (typeof server.dlURL !== "string") {
      throw new Error("Download URL string missing from server definition (dlURL)");
    }
    if (typeof server.ulURL !== "string") {
      throw new Error("Upload URL string missing from server definition (ulURL)");
    }
    if (typeof server.pingURL !== "string") {
      throw new Error("Ping URL string missing from server definition (pingURL)");
    }
    if (typeof server.getIpURL !== "string") {
      throw new Error("GetIP URL string missing from server definition (getIpURL)");
    }
  },

  addTestPoint: function (server) {
    this._checkServerDefinition(server);
    if (this._state === 0) this._state = 1;
    if (this._state !== 1) {
      throw new Error("Cannot add a server after server selection");
    }
    this._settings.mpot = true;
    this._serverList.push(server);
  },

  addTestPoints: function (list) {
    for (let i = 0; i < list.length; i++) {
      this.addTestPoint(list[i]);
    }
  },

  loadServerList: function (url, result) {
    if (this._state === 0) this._state = 1;
    if (this._state !== 1) {
      throw new Error("Cannot add a server after server selection");
    }
    this._settings.mpot = true;
    const xhr = new XMLHttpRequest();
    xhr.onload = function () {
      try {
        const servers = JSON.parse(xhr.responseText);
        for (let i = 0; i < servers.length; i++) {
          this._checkServerDefinition(servers[i]);
        }
        this.addTestPoints(servers);
        result(servers);
      } catch (e) {
        result(null);
      }
    }.bind(this);
    xhr.onerror = function () {
      result(null);
    };
    xhr.open("GET", url, true);
    xhr.send();
  },

  getSelectedServer: function () {
    if (this._state < 2 || this._selectedServer === null) {
      throw new Error("No server is selected");
    }
    return this._selectedServer;
  },

  setSelectedServer: function (server) {
    this._checkServerDefinition(server);
    if (this._state === 3) {
      throw new Error("Cannot select a server while the test is running");
    }
    this._selectedServer = server;
    this._state = 2;
  },

  selectServer: function (result) {
    if (this._state !== 1) {
      if (this._state === 0) throw new Error("No test points added");
      if (this._state === 2) throw new Error("Server already selected");
      if (this._state >= 3) throw new Error("Cannot select a server while the test is running");
    }
    if (this._selectServerCalled) {
      throw new Error("selectServer already called");
    }
    this._selectServerCalled = true;

    const nowMs = function () {
      return typeof performance !== "undefined" && performance.now
        ? performance.now()
        : Date.now();
    };

    const select = function (serverList, selected) {
      const PING_TIMEOUT = 2000;
      const ping = function (url, rtt) {
        const targetUrl = url + (url.indexOf("?") !== -1 ? "&" : "?") + "cors=true&r=" + Math.random();
        const xhr = new XMLHttpRequest();
        const t0 = nowMs();
        xhr.onload = function () {
          if (xhr.status >= 200 && xhr.status < 300 && xhr.responseText.length === 0) {
            let instspd = nowMs() - t0;
            try {
              const entries = performance.getEntriesByName(targetUrl);
              if (entries && entries.length > 0) {
                const p = entries[entries.length - 1];
                let d = p.responseStart - p.requestStart;
                if (d <= 0) d = p.duration;
                if (d > 0 && d < instspd) instspd = d;
              }
            } catch (e) {}
            rtt(instspd);
          } else {
            rtt(-1);
          }
        };
        xhr.onerror = function () {
          rtt(-1);
        };
        xhr.ontimeout = function () {
          rtt(-1);
        };
        xhr.open("GET", targetUrl, true);
        xhr.timeout = PING_TIMEOUT;
        xhr.send();
      };

      const PINGS = 3;
      const SLOW_THRESHOLD = 500;
      const checkServer = function (server, done) {
        let i = 0;
        server.pingT = -1;
        if (
          location.protocol === "https:" &&
          server.server.substring(0, 7).toLowerCase() === "http://"
        ) {
          done();
          return;
        }
        const nextPing = function () {
          if (i++ === PINGS) {
            done();
            return;
          }
          ping(server.server + server.pingURL, function (t) {
            if (t >= 0) {
              if (t < server.pingT || server.pingT === -1) server.pingT = t;
              if (t < SLOW_THRESHOLD) nextPing();
              else done();
            } else {
              done();
            }
          });
        };
        nextPing();
      };

      let idx = 0;
      const done = function () {
        let best = null;
        for (let j = 0; j < serverList.length; j++) {
          if (
            serverList[j].pingT !== -1 &&
            (best === null || serverList[j].pingT < best.pingT)
          ) {
            best = serverList[j];
          }
        }
        selected(best);
      };
      const nextServer = function () {
        if (idx === serverList.length) {
          done();
          return;
        }
        checkServer(serverList[idx++], nextServer);
      };
      nextServer();
    };

    const CONCURRENCY = Math.min(6, Math.max(1, this._serverList.length));
    const serverLists = [];
    for (let i = 0; i < CONCURRENCY; i++) {
      serverLists[i] = [];
    }
    for (let i = 0; i < this._serverList.length; i++) {
      serverLists[i % CONCURRENCY].push(this._serverList[i]);
    }
    let completed = 0;
    let bestServer = null;
    for (let i = 0; i < CONCURRENCY; i++) {
      select(
        serverLists[i],
        function (server) {
          if (server !== null) {
            if (bestServer === null || server.pingT < bestServer.pingT) {
              bestServer = server;
            }
          }
          completed++;
          if (completed === CONCURRENCY) {
            this._selectedServer = bestServer;
            this._state = 2;
            if (result) result(bestServer);
          }
        }.bind(this)
      );
    }
  },

  start: function () {
    if (this._state === 3) throw new Error("Test already running");
    if (this._state === 1) {
      throw new Error("When using multiple points of test, you must call selectServer before starting");
    }

    if (this.worker) {
      try {
        this.worker.terminate();
      } catch (e) {}
      this.worker = null;
    }

    const worker = new Worker("speedtest_worker.js?v=2.0");
    const run = {
      worker: worker,
      updater: null,
      abortTimeout: null,
      ended: false,
      prevData: null
    };

    const isCurrentRun = function () {
      return this._activeRun === run && this.worker === worker;
    }.bind(this);

    const armAbortTimeout = function () {
      if (run.abortTimeout !== null) clearTimeout(run.abortTimeout);
      run.abortTimeout = setTimeout(
        function () {
          if (this._activeRun === run && this.worker === run.worker) {
            run.finish(true);
          }
        }.bind(this),
        1200
      );
    }.bind(this);

    const finish = function (aborted) {
      if (run.ended) return;
      run.ended = true;
      if (run.updater !== null) {
        clearInterval(run.updater);
        run.updater = null;
      }
      if (run.abortTimeout !== null) {
        clearTimeout(run.abortTimeout);
        run.abortTimeout = null;
      }
      try {
        worker.terminate();
      } catch (e) {}

      if (!isCurrentRun()) return;
      this._activeRun = null;
      this.worker = null;
      this.updater = null;
      this._state = 4;
      try {
        if (this.onend) this.onend(aborted);
      } catch (e) {
        console.error("Speedtest onend callback threw exception:", e);
      }
    }.bind(this);

    run.armAbortTimeout = armAbortTimeout;
    run.finish = finish;
    this._activeRun = run;
    this.worker = worker;

    worker.onmessage = function (e) {
      if (!isCurrentRun() || run.ended) return;
      let data;
      try {
        data = JSON.parse(e.data);
      } catch (err) {
        return;
      }
      if (data.abortPending && run.abortTimeout !== null) {
        armAbortTimeout();
      }
      if (e.data === run.prevData) return;
      run.prevData = e.data;
      try {
        if (this.onupdate) this.onupdate(data);
      } catch (err) {
        console.error("Speedtest onupdate callback threw exception:", err);
      }
      if (data.testState >= 4) {
        finish(data.testState === 5);
      }
    }.bind(this);

    worker.onerror = function (err) {
      console.error("Speedtest Web Worker error:", err);
      finish(true);
    };

    run.updater = setInterval(function () {
      if (isCurrentRun() && !run.ended) {
        worker.postMessage("status");
      }
    }, 150);
    this.updater = run.updater;

    if (this._state === 2 && this._selectedServer) {
      this._settings.url_dl = this._selectedServer.server + this._selectedServer.dlURL;
      this._settings.url_ul = this._selectedServer.server + this._selectedServer.ulURL;
      this._settings.url_ping = this._selectedServer.server + this._selectedServer.pingURL;
      this._settings.url_getIp = this._selectedServer.server + this._selectedServer.getIpURL;
      if (typeof this._originalExtra !== "undefined") {
        this._settings.telemetry_extra = JSON.stringify({
          server: this._selectedServer.name,
          extra: this._originalExtra
        });
      } else {
        this._settings.telemetry_extra = JSON.stringify({
          server: this._selectedServer.name
        });
      }
    }

    this._state = 3;
    worker.postMessage("start " + JSON.stringify(this._settings));
  },

  abort: function () {
    if (this._state < 3) {
      throw new Error("Cannot abort a test that has not started yet");
    }
    const run = this._activeRun;
    if (this._state < 4 && run && this.worker === run.worker) {
      run.worker.postMessage("abort");
      if (!run.ended && run.abortTimeout === null) {
        run.armAbortTimeout();
      }
    }
  }
};
