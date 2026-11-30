#!/usr/bin/env python3
"""Imite scripts/recreate.php : recrée un conteneur simulé à partir de son modèle Unraid (ports publiés)."""
import glob
import importlib.util
import json
import os
import random
import sys
import xml.etree.ElementTree as ET

spec = importlib.util.spec_from_file_location("mock", os.path.join(os.path.dirname(os.path.abspath(__file__)), "mock.py"))
m = importlib.util.module_from_spec(spec)
spec.loader.exec_module(m)

if os.environ.get("VMNET_RECREATE_FAIL"):
    print("création impossible : simulation d'échec", file=sys.stderr)
    sys.exit(6)
name = sys.argv[1]
tpl = None
for f in glob.glob(os.environ["VMNET_DOCKERMAN_TEMPLATES"] + "/*.xml"):
    r = ET.parse(f).getroot()
    if (r.findtext("Name") or "").strip() == name:
        tpl = r
if tpl is None:
    print("modèle introuvable", file=sys.stderr)
    sys.exit(4)
ports = {}
for c in tpl.findall("Config"):
    if (c.get("Type") or "").lower() == "port":
        ports[c.get("Target") + "/" + (c.get("Mode") or "tcp")] = (c.text or "").strip() or c.get("Default") or ""
if tpl.get("version") != "2":
    for p in tpl.findall("Networking/Publish/Port"):
        ports[p.findtext("ContainerPort").strip() + "/" + (p.findtext("Protocol") or "tcp").strip()] = p.findtext("HostPort").strip()
st = m.load()
old = st["containers"].get(name)
if not old:
    sys.exit(5)
for dn in st["dnets"].values():
    dn["members"].pop(name, None)
new = dict(old)
new["id"] = "%012x" % random.getrandbits(48)
new["ports"] = ports
new["networks"] = {"bridge": {"ip": "172.17.0.%d" % random.randint(100, 200)}} if old.get("mode", "bridge") == "bridge" else {}
st["containers"][name] = new
st.setdefault("recreated", []).append(name)
m.save(st)
print(json.dumps({"ok": True, "name": name}))
