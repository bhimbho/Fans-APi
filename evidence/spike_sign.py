"""Throwaway spike: one signed guest request per rules file, to see whether
the public profile endpoint answers. Prints status and response shape only."""
import hashlib
import http.cookiejar
import json
import os
import sys
import time
import urllib.error
import urllib.request

rules = json.load(open(sys.argv[1]))
UA = "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36"
xbc = hashlib.sha1(os.urandom(16)).hexdigest()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def sign(path, user_id="0"):
    t = str(int(time.time() * 1000))
    sha = hashlib.sha1("\n".join([rules["static_param"], t, path, user_id]).encode()).hexdigest()
    checksum = sum(ord(sha[i]) for i in rules["checksum_indexes"]) + rules["checksum_constant"]
    fmt = rules.get("format") or (rules["prefix"] + ":{}:{:x}:" + rules["suffix"])
    return t, fmt.format(sha, abs(checksum))


def get(path):
    t, s = sign(path)
    req = urllib.request.Request("https://onlyfans.com" + path, headers={
        "User-Agent": UA,
        "Accept": "application/json, text/plain, */*",
        "app-token": rules.get("app_token") or rules.get("app-token"),
        "sign": s,
        "time": t,
        "user-id": "0",
        "x-bc": xbc,
    })
    try:
        with opener.open(req, timeout=15) as r:
            return r.status, r.read()
    except urllib.error.HTTPError as e:
        return e.code, e.read()


for path in ["/api2/v2/init", "/api2/v2/users/madison420ivy"]:
    status, body = get(path)
    print(path, status, len(body), "bytes")
    try:
        d = json.loads(body)
        if isinstance(d, dict):
            print("  keys:", sorted(d.keys())[:60])
            if "error" in d:
                print("  error:", d["error"])
        else:
            print("  type:", type(d).__name__)
    except ValueError:
        print("  non-JSON body:", body[:120])
