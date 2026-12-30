A docker version of LibreSpeed is available on docker hub: [https://hub.docker.com/r/adolfintel/speedtest/](https://hub.docker.com/r/adolfintel/speedtest/)

## Downloading from Docker hub
To download LibreSpeed from the docker hub, use this command:

```
docker pull adolfintel/speedtest
```

You will now have a new docker image called `adolfintel/speedtest`.

## Standalone mode
If you want to install LibreSpeed on a single server, you need to configure it in standalone mode. To do this, set the `MODE` environment variable to `standalone`.

The test can be accessed on port 80.

Here's a list of additional environment variables available in this mode:
* __`TITLE`__: Title of your speedtest. If not set, it can be changed in the admin panel
* __`TELEMETRY`__: Whether to enable telemetry or not. Default value: `false`
* __`ENABLE_ID_OBFUSCATION`__: Only needed to open result links shared by older versions with this option. New links are always signed and cannot be guessed. Default value: `false`
* __`TRAFFIC_LIMIT_IP_GB`__: Test traffic in GB (downloads and uploads together) one IP may use per hour, `0` for no limit. Default value: `20`
* __`TRAFFIC_LIMIT_DAILY_GB`__: Test traffic in GB per day for the whole server, `0` for no limit. Default value: `0`
* __`REDACT_IP_ADDRESSES`__: When set to true with telemetry enabled, IP addresses and hostnames are redacted from the collected telemetry, for better privacy. If not set, it can be changed in the admin panel (off by default)
* __`PASSWORD`__: Initial password of the admin panel (`ADMIN_USER` and `ADMIN_PASSWORD` can be used instead). If not set, no admin account is created.
* __`TIMEZONE`__: Time zone of the times shown in the admin panel, CSV export and result images. If not set, it can be changed in the admin panel. Default value: `Europe/Istanbul`
* __`TELEMETRY_RATE_LIMIT`__: Maximum number of results stored per IP and hour, `0` for no limit. Default value: `60`
* __`EMAIL`__: Email address for GDPR requests. If not set, it can be changed in the admin panel. Set one of them when telemetry is enabled.
* __`IPINFO_APIKEY`__: API key for ipinfo.io. Optional, but required if you expect to serve a large number of tests
* __`DISABLE_IPINFO`__: If set to true, ISP info and distance will not be fetched from ipinfo.io. Default: value: `false`
* __`DISTANCE`__: When `DISABLE_IPINFO` is set to false, this specifies how the distance from the server is measured. Can be either `km` for kilometers, `mi` for miles, or an empty string to disable distance measurement. Default value: `km`
* __`WEBPORT`__: Allows choosing a custom port for the included web server. Default value: `80`. Note that you will have to expose it through docker with the -p argument

If telemetry is enabled, an admin panel is available at `http://your.server/admin/`. Set `ADMIN_PASSWORD` (or `PASSWORD`) to create the first account, and mount `/database` (`-v speedtest-data:/database`) to keep the data when the container is replaced.

###### Example
This command starts LibreSpeed in standalone mode, with the default settings, on port 80:

```
docker run -e MODE=standalone -p 80:80 -it adolfintel/speedtest
```

This command starts LibreSpeed in standalone mode, with telemetry and an admin password, on port 86:

```
docker run -e MODE=standalone -e TELEMETRY=true -e PASSWORD="yourPasswordHere" -e WEBPORT=86 -p 86:86 -it adolfintel/speedtest
```

## Multiple Points of Test
For multiple servers, you need to set up 1+ LibreSpeed backends, and 1 LibreSpeed frontend.

### Backend mode
In backend mode, LibreSpeed provides only a test point with no UI. To do this, set the `MODE` environment variable to `backend`.

The following backend files can be accessed on port 80: `garbage.php`, `empty.php`, `getIP.php`

Here's a list of additional environment variables available in this mode:
* __`IPINFO_APIKEY`__: API key for ipinfo.io. Optional, but required if you expect to serve a large number of tests

###### Example:
This command starts LibreSpeed in backend mode, with the default settings, on port 80:
```
docker run -e MODE=backend -p 80:80 -it adolfintel/speedtest
```

### Frontend mode
In frontend mode, LibreSpeed serves clients the Web UI and a list of servers. To do this:
* Set the `MODE` environment variable to `frontend`
* Create a servers.json file with your test points. The syntax is the following:
    ```
    [
        {
            "name": "Friendly name for Server 1",
            "server" :"//server1.mydomain.com/",
            "dlURL" :"garbage.php",
            "ulURL" :"empty.php",
            "pingURL" :"empty.php",
            "getIpURL" :"getIP.php"
        },
        {
            "name": "Friendly name for Server 2",
            "server" :"https://server2.mydomain.com/",
            "dlURL" :"garbage.php",
            "ulURL" :"empty.php",
            "pingURL" :"empty.php",
            "getIpURL" :"getIP.php"
        },
        ...more servers...
    ]
    ```
    Note: if a server only supports HTTP or HTTPS, specify the protocol in the server field. If it supports both, just use `//`.
* Mount this file to `/servers.json` in the container (example at the end of this file)
    
The test can be accessed on port 80.

Here's a list of additional environment variables available in this mode:
* __`TITLE`__: Title of your speedtest. If not set, it can be changed in the admin panel
* __`TELEMETRY`__: Whether to enable telemetry or not. Default value: `false`
* __`ENABLE_ID_OBFUSCATION`__: Only needed to open result links shared by older versions with this option. New links are always signed and cannot be guessed. Default value: `false`
* __`TRAFFIC_LIMIT_IP_GB`__: Test traffic in GB (downloads and uploads together) one IP may use per hour, `0` for no limit. Default value: `20`
* __`TRAFFIC_LIMIT_DAILY_GB`__: Test traffic in GB per day for the whole server, `0` for no limit. Default value: `0`
* __`REDACT_IP_ADDRESSES`__: When set to true with telemetry enabled, IP addresses and hostnames are redacted from the collected telemetry, for better privacy. If not set, it can be changed in the admin panel (off by default)
* __`PASSWORD`__: Initial password of the admin panel (`ADMIN_USER` and `ADMIN_PASSWORD` can be used instead). If not set, no admin account is created.
* __`TIMEZONE`__: Time zone of the times shown in the admin panel, CSV export and result images. If not set, it can be changed in the admin panel. Default value: `Europe/Istanbul`
* __`TELEMETRY_RATE_LIMIT`__: Maximum number of results stored per IP and hour, `0` for no limit. Default value: `60`
* __`EMAIL`__: Email address for GDPR requests. If not set, it can be changed in the admin panel. Set one of them when telemetry is enabled.
* __`DISABLE_IPINFO`__: If set to true, ISP info and distance will not be fetched from ipinfo.io. Default: value: `false`
* __`DISTANCE`__: When `DISABLE_IPINFO` is set to false, this specifies how the distance from the server is measured. Can be either `km` for kilometers, `mi` for miles, or an empty string to disable distance measurement. Default value: `km`
* __`WEBPORT`__: Allows choosing a custom port for the included web server. Default value: `80`

###### Example
This command starts LibreSpeed in frontend mode, with a given `servers.json` file, and with telemetry and an admin password:
```
docker run -e MODE=frontend -e TELEMETRY=true -e PASSWORD="yourPasswordHere" -v $(pwd)/servers.json:/servers.json -p 80:80 -it adolfintel/speedtest
```
