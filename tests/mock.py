#!/usr/bin/env python3
"""Simulateur minimal de virsh, docker et ip pour tester vmnetworks hors d'Unraid.
L'état est conservé dans $VMNET_MOCK_STATE (JSON)."""
import json
import os
import random
import re
import sys
import uuid
import xml.etree.ElementTree as ET

STATE_FILE = os.environ.get("VMNET_MOCK_STATE", "/tmp/vmnet-mock/state.json")
LOG_FILE = os.path.join(os.path.dirname(STATE_FILE), "calls.log")


def load():
    with open(STATE_FILE) as f:
        st = json.load(f)
    # PHP réécrit les objets vides en listes vides : on les remet en dictionnaires.
    for k in ("nets", "vms", "containers", "dnets"):
        if isinstance(st.get(k), list):
            st[k] = {}
    for dn in st["dnets"].values():
        for k in ("members", "options"):
            if isinstance(dn.get(k), list):
                dn[k] = {}
    for c in st["containers"].values():
        for k in ("networks", "labels", "ports", "mounts"):
            if isinstance(c.get(k), list):
                c[k] = {}
    return st


def save(st):
    with open(STATE_FILE, "w") as f:
        json.dump(st, f, indent=1)
    write_proc(st)


def die(msg, rc=1):
    print("error: " + msg)
    sys.exit(rc)


def opt(args, name, default=None):
    if name in args:
        i = args.index(name)
        return args[i + 1]
    return default


# ------------------------------------------------------------------ virsh

def live_of(vm):
    """Cartes de la VM en cours d'exécution (peuvent différer de la configuration enregistrée)."""
    return vm.get("live_ifaces", vm["ifaces"])


def snapshot_live(vm):
    """Avant un changement « au prochain démarrage » sur une VM allumée : on fige l'état en cours."""
    if vm["state"] == "running" and "live_ifaces" not in vm:
        vm["live_ifaces"] = json.loads(json.dumps(vm["ifaces"]))

def virsh(args, st):
    cmd = args[0]
    nets = st["nets"]
    vms = st["vms"]
    if cmd == "net-list":
        print("\n".join(sorted(nets)))
    elif cmd == "net-info":
        n = nets.get(args[1]) or die("network not found")
        root = ET.fromstring(n["xml"])
        print(f"Name:           {args[1]}\nUUID:           {root.findtext('uuid')}\nActive:         {'yes' if n['active'] else 'no'}\n"
              f"Persistent:     yes\nAutostart:      {'yes' if n['autostart'] else 'no'}\nBridge:         {root.find('bridge').get('name')}")
    elif cmd == "net-dumpxml":
        name = args[-1]
        n = nets.get(name) or die(f"Network not found: no network with matching name '{name}'")
        print(n["xml"])
    elif cmd == "net-define":
        xml = open(args[1]).read()
        root = ET.fromstring(xml)
        name = root.findtext("name")
        if root.find("uuid") is None:
            u = ET.SubElement(root, "uuid")
            u.text = nets[name]["uuid"] if name in nets else str(uuid.uuid4())
        if root.find("bridge") is None:
            die("bridge required")
        xmlout = ET.tostring(root, encoding="unicode")
        if name in nets:
            nets[name]["xml"] = xmlout
        else:
            nets[name] = {"xml": xmlout, "active": False, "autostart": False, "uuid": root.findtext("uuid")}
        save(st)
        print(f"Network {name} defined from {args[1]}")
    elif cmd == "net-start":
        n = nets.get(args[1]) or die("not found")
        if n["active"]:
            die("Requested operation is not valid: network is already active")
        n["active"] = True
        save(st)
        print(f"Network {args[1]} started")
    elif cmd == "net-destroy":
        n = nets.get(args[1]) or die("not found")
        if not n["active"]:
            die("network is not active")
        n["active"] = False
        save(st)
    elif cmd == "net-autostart":
        n = nets.get(args[1]) or die("not found")
        n["autostart"] = "--disable" not in args
        save(st)
    elif cmd == "net-undefine":
        nets.pop(args[1], None) or die("not found")
        save(st)
    elif cmd == "net-update":
        name, op, section, snippet = args[1], args[2], args[3], args[4]
        n = nets.get(name) or die("not found")
        if "--live" in args and not n["active"]:
            die("network is not running")
        root = ET.fromstring(n["xml"])
        el = ET.fromstring(snippet)
        if section == "ip-dhcp-host":
            ip = root.find("ip")
            dh = ip.find("dhcp")
            if dh is None:
                dh = ET.SubElement(ip, "dhcp")
            if op.startswith("add"):
                for h in dh.findall("host"):
                    if h.get("mac") == el.get("mac"):
                        die("there is an existing dhcp host entry in network that matches")
                dh.append(el)
            else:
                found = [h for h in dh.findall("host") if h.get("mac") == el.get("mac")]
                if not found:
                    die("couldn't locate a matching dhcp host entry")
                dh.remove(found[0])
        elif section == "dns-host":
            dns = root.find("dns")
            if dns is None:
                dns = ET.Element("dns")
                root.insert(list(root).index(root.find("ip")), dns)
            if op.startswith("add"):
                for h in dns.findall("host"):
                    if h.get("ip") == el.get("ip"):
                        die("there is already at least one DNS HOST record with a matching field")
                dns.append(el)
            else:
                found = [h for h in dns.findall("host") if h.get("ip") == el.get("ip")]
                if not found:
                    die("couldn't locate a matching DNS HOST record")
                dns.remove(found[0])
        else:
            die("unsupported section")
        n["xml"] = ET.tostring(root, encoding="unicode")
        save(st)
        print("Updated network")
    elif cmd == "list":
        print("\n".join(vms.keys()))
        print()
    elif cmd == "domstate":
        vm = vms.get(args[1]) or die("domain not found")
        print(vm["state"])
    elif cmd == "domiflist":
        vm = vms.get(args[-1]) or die("domain not found")
        print(" Interface   Type     Source    Model    MAC")
        print("-------------------------------------------------------")
        for i, itf in enumerate(vm["ifaces"] if "--inactive" in args else live_of(vm)):
            tap = f"vnet{i}" if vm["state"] == "running" else "-"
            if itf["type"] == "ethernet":      # Wi-Fi direct : la cible (shim-wlan0) est fixée dans le XML
                tap = itf["target"]
            print(f" {tap}       {itf['type']}   {itf['source']}    {itf['model']}   {itf['mac']}")
        print()
    elif cmd == "domifaddr":
        vm = vms.get(args[1]) or die("domain not found")
        print(" Name       MAC address          Protocol     Address")
        print("-------------------------------------------------------------------------------")
        if vm["state"] == "running":
            for i, itf in enumerate(vm["ifaces"]):
                if itf.get("ip"):
                    print(f" vnet{i}      {itf['mac']}    ipv4         {itf['ip']}/24")
        print()
    elif cmd == "attach-interface":
        vm = vms.get(opt(args, "--domain")) or die("domain not found")
        if "--live" in args and vm["state"] != "running":
            die("domain is not running")
        if "--live" in args and vm.get("no_hotplug"):
            die("Failed to attach interface\nerror: internal error: No more available PCI slots")
        new = {"type": opt(args, "--type"), "source": opt(args, "--source"), "model": opt(args, "--model"), "mac": opt(args, "--mac"), "ip": ""}
        if "--live" in args:
            if "live_ifaces" in vm:
                vm["live_ifaces"].append(dict(new))
        else:
            snapshot_live(vm)
        vm["ifaces"].append(new)
        save(st)
        print("Interface attached successfully")
    elif cmd == "attach-device":
        vm = vms.get(args[1]) or die("domain not found")
        if "--live" in args and vm["state"] != "running":
            die("domain is not running")
        if "--live" in args and vm.get("no_hotplug"):
            die("Failed to attach device\nerror: internal error: No more available PCI slots")
        el = ET.parse(args[2]).getroot()
        if el.tag != "interface" or el.get("type") != "ethernet":
            die("mock: attach-device ne gère que les cartes ethernet")
        new = {"type": "ethernet", "source": "-", "target": el.find("target").get("dev"),
               "model": el.find("model").get("type"), "mac": el.find("mac").get("address"), "ip": ""}
        if "--live" in args:
            if "live_ifaces" in vm:
                vm["live_ifaces"].append(dict(new))
        else:
            snapshot_live(vm)
        vm["ifaces"].append(new)
        save(st)
        print("Device attached successfully")
    elif cmd == "dumpxml":
        vm = vms.get(args[-1]) or die("domain not found")
        out = ["<domain type='kvm'>", "  <name>%s</name>" % args[-1], "  <devices>"]
        for i, itf in enumerate(vm["ifaces"]):
            src = "<source network='%s'/>" % itf["source"] if itf["type"] == "network" else "<source bridge='%s'/>" % itf["source"]
            if itf["type"] == "ethernet":
                src = "<target dev='%s' managed='no'/>" % itf["target"]
            out.append("    <interface type='%s'>\n      <mac address='%s'/>\n      %s\n      <model type='%s'/>\n"
                       "      <address type='pci' domain='0x0000' bus='0x0%d' slot='0x00' function='0x0'/>\n    </interface>" % (itf["type"], itf["mac"], src, itf["model"], i + 1))
        out += ["  </devices>", "</domain>"]
        print("\n".join(out))
    elif cmd == "update-device":
        vm = vms.get(args[1]) or die("domain not found")
        el = ET.parse(args[2]).getroot()
        mac = el.find("mac").get("address")
        itf = next((i for i in vm["ifaces"] if i["mac"] == mac), None) or die("device not found")
        if "--live" in args and vm["state"] == "running" and (vm.get("no_hotplug") or itf["type"] != el.get("type")):
            die("Operation not supported: unable to change config on 'network' network type")
        if el.find("model") is None or el.find("model").get("type") != itf["model"] or el.find("address") is None:
            die("cannot modify network device model or address")
        if "--live" in args:
            for li in vm.get("live_ifaces", []):
                if li["mac"] == mac:
                    li["type"], li["source"] = el.get("type"), el.find("source").get("bridge")
        else:
            snapshot_live(vm)
        itf["type"] = el.get("type")
        itf["source"] = el.find("source").get("bridge") or el.find("source").get("network")
        save(st)
        print("Device updated successfully")
    elif cmd == "detach-interface":
        vm = vms.get(opt(args, "--domain")) or die("domain not found")
        mac = opt(args, "--mac")
        typ = opt(args, "--type")
        for i in vm["ifaces"] + live_of(vm):
            if i["mac"] == mac and i["type"] != typ:   # virsh exige le bon type de carte
                die("No interface found whose type is %s and MAC address is %s" % (typ, mac))
        if "--live" in args:
            if mac not in [i["mac"] for i in live_of(vm)]:
                die("No interface found whose type is bridge and MAC address is " + mac)
            if "live_ifaces" in vm:
                vm["live_ifaces"] = [i for i in vm["live_ifaces"] if i["mac"] != mac]
        else:
            snapshot_live(vm)
        before = len(vm["ifaces"])
        vm["ifaces"] = [i for i in vm["ifaces"] if i["mac"] != mac]
        if len(vm["ifaces"]) == before:
            die("No interface found whose type is bridge and MAC address is " + mac)
        save(st)
        print("Interface detached successfully")
    else:
        die("unknown virsh command " + cmd)


# ------------------------------------------------------------------ docker

def nginx_test(c, conf_path):
    """Vérifie la configuration avec un vrai nginx, en traduisant les chemins du conteneur."""
    import subprocess, tempfile
    m = c.get("mounts", {})
    host = lambda p: next((src + p[len(dst):] for dst, src in m.items() if p.startswith(dst + "/")), p)
    text = open(host(conf_path)).read()
    data = m.get("/data", "/tmp")
    os.makedirs(data, exist_ok=True)
    if not os.path.exists(data + "/cert.pem"):
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=test",
                        "-keyout", data + "/key.pem", "-out", data + "/cert.pem"], capture_output=True)
    text = text.replace("include /etc/nginx/modules/*.conf;", "load_module /usr/lib/nginx/modules/ngx_stream_module.so;")
    text = text.replace("/data/", data + "/")
    with tempfile.NamedTemporaryFile("w", suffix=".conf", delete=False) as f:
        f.write(text)
    r = subprocess.run(["nginx", "-t", "-q", "-c", f.name, "-e", "/dev/stderr"], capture_output=True, text=True)
    sys.stdout.write(r.stdout + r.stderr)
    if r.returncode:
        sys.exit(1)


def write_proc(st):
    """/proc/net/tcp simulé : ports de base de l'hôte + ports publiés par les conteneurs."""
    d = os.environ.get("VMNET_PROC_NET")
    if not d:
        return
    ports = set(st.get("host_ports", []))
    for c in st["containers"].values():
        if c.get("state") == "running":
            ports.update(int(hp) for hp in c.get("ports", {}).values() if hp)
    lines = ["  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode"]
    for i, p in enumerate(sorted(ports)):
        lines.append("   %d: 00000000:%04X 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 %d" % (i, p, 1000 + i))
    lines.append("   99: 0100007F:1F90 0A00000A:D431 01 00000000:00000000 00:00000000 00000000     0        0 9999")
    os.makedirs(d, exist_ok=True)
    open(d + "/tcp", "w").write("\n".join(lines) + "\n")
    open(d + "/tcp6", "w").write(lines[0] + "\n")


def docker(args, st):
    cts = st["containers"]
    dnets = st["dnets"]
    cmd = args[0]
    if cmd == "version":
        print("27.5.1")
    elif cmd == "ps":
        print("\n".join(c["id"] for c in cts.values()))
    elif cmd == "inspect":
        fmt = args[args.index("--format") + 1]
        ids = args[args.index("--format") + 2:]
        for i in ids:
            c = next((c for c in cts.values() if c["id"] == i or c["name"] == i), None)
            if not c:
                die("No such object: " + i)
            nets = {k: {"IPAddress": v["ip"], "MacAddress": v.get("mac", "02:42:ac:11:00:02")} for k, v in c["networks"].items()}
            published = {k: [{"HostIp": "0.0.0.0", "HostPort": hp}] if hp else None for k, hp in c.get("ports", {}).items()}
            exposed = {k: {} for k in c.get("exposed", [])} or None
            print(json.dumps(["/" + c["name"], c["state"], c["image"], c.get("labels") or None, nets, published, exposed, c.get("mode", "bridge")]))
    elif cmd == "container" and args[1] == "inspect":
        if args[2] not in cts:
            die("No such container: " + args[2])
        print("[{}]")
    elif cmd == "image" and args[1] == "inspect":
        if args[2] not in st["images"]:
            die("No such image: " + args[2])
        print("[{}]")
    elif cmd == "build":
        st["images"].append(opt(args, "-t"))
        save(st)
        print("Successfully built")
    elif cmd == "run":
        name = opt(args, "--name")
        labels = {}
        for i, a in enumerate(args):
            if a == "--label":
                k, v = args[i + 1].split("=", 1)
                labels[k] = v
        ports, mounts = {}, {}
        for i, a in enumerate(args):
            if a == "-p":
                hp, cp = args[i + 1].split(":")
                ports[cp + "/tcp"] = hp
            if a == "-v":
                src, dst = args[i + 1].split(":")[:2]
                mounts[dst] = src
        cts[name] = {"id": "%012x" % random.getrandbits(48), "name": name, "state": "running", "image": args[-1], "labels": labels,
                     "networks": {"bridge": {"ip": "172.17.0.%d" % random.randint(2, 250)}}, "ports": ports, "mounts": mounts}
        save(st)
        print(cts[name]["id"])
    elif cmd == "start":
        cts[args[1]]["state"] = "running"
        save(st)
    elif cmd == "rm":
        cts.pop(args[-1], None)
        for dn in dnets.values():
            dn["members"].pop(args[-1], None)
        save(st)
    elif cmd == "exec":
        c = cts.get(args[1]) or die("No such container: " + args[1])
        if args[2] == "nginx" and "-t" in args:
            nginx_test(c, opt(args, "-c"))
        else:
            print("")
    elif cmd == "network":
        sub = args[1]
        if sub == "ls":
            print("\n".join(dn["id"] for dn in dnets.values()))
        elif sub == "inspect":
            if "--format" in args:
                fmt = args[args.index("--format") + 1]
                targets = args[args.index("--format") + 2:]
            else:
                fmt, targets = None, args[2:]
            for t in targets:
                dn = dnets.get(t) or next((d for d in dnets.values() if d["id"] == t), None)
                if not dn:
                    die("network %s not found" % t)
                if fmt == "{{json .}}":
                    print(json.dumps({"Name": dn["name"], "Driver": dn["driver"], "Options": dn["options"],
                                      "IPAM": {"Config": [{"Subnet": dn["subnet"], "Gateway": dn["gateway"]}]},
                                      "Containers": {cts[m]["id"]: {"Name": m, "IPv4Address": ip + "/24"} for m, ip in dn["members"].items() if m in cts}}))
                elif fmt and "Gateway" in fmt:
                    print((dn["gateway"] or "") + " ")
                elif fmt and fmt.startswith("{{.Name}}|"):
                    print(dn["name"] + "|" + (dn["subnet"] + " " if dn["subnet"] else ""))
                else:
                    print("[{}]")
        elif sub == "create":
            name = args[-1]
            if name in dnets:
                die("network with name %s already exists" % name)
            options = {}
            for i, a in enumerate(args):
                if a == "-o":
                    k, v = args[i + 1].split("=", 1)
                    options[k] = v
            dnets[name] = {"id": "%012x" % random.getrandbits(48), "name": name, "driver": opt(args, "-d"), "options": options,
                           "subnet": opt(args, "--subnet"), "gateway": opt(args, "--gateway"), "range": opt(args, "--ip-range"), "members": {}}
            save(st)
            print(dnets[name]["id"])
        elif sub == "connect":
            ip = opt(args, "--ip", "")
            net, ct = args[-2], args[-1]
            dn = dnets.get(net) or die("network %s not found" % net)
            c = cts.get(ct) or die("No such container: " + ct)
            if ip and ip in dn["members"].values():
                die("Address already in use")
            if ip and ip == dn.get("gateway"):
                die("Address already in use")
            ip = ip or "10.99.0.%d" % random.randint(2, 250)
            dn["members"][ct] = ip
            c["networks"][net] = {"ip": ip}
            save(st)
        elif sub == "disconnect":
            net, ct = args[-2], args[-1]
            if net in dnets:
                dnets[net]["members"].pop(ct, None)
            if ct in cts:
                cts[ct]["networks"].pop(net, None)
            save(st)
        elif sub == "rm":
            dnets.pop(args[2], None) or die("network not found")
            save(st)
        else:
            die("unknown docker network " + sub)
    else:
        die("unknown docker command " + cmd)


# ------------------------------------------------------------------ ip

def ipcmd(args, st):
    pn = st.setdefault("proxy_neigh", [])
    if args[:2] == ["-force", "-batch"]:
        for line in open(args[2]).read().splitlines():
            f = line.split()
            if len(f) == 6 and f[0] == "neigh" and f[2] == "proxy":
                key = f[3] + " " + f[5]
                if f[1] in ("add", "replace") and key not in pn:
                    pn.append(key)
                elif f[1] == "del" and key in pn:
                    pn.remove(key)
        save(st)
        return
    if args[:4] == ["-4", "neigh", "show", "proxy"]:
        dev = args[-1]
        for key in pn:
            ip, d = key.split()
            if d == dev:
                print("%s dev %s  proxy" % (ip, d))
        return
    addrs = st.get("addrs") or {}   # PHP json_encode : un tableau vide devient []
    st["addrs"] = addrs
    if args[:2] == ["addr", "add"] or args[:2] == ["addr", "del"]:
        a, dev = args[2], args[4]
        if not os.path.isdir(os.path.join(os.environ.get("VMNET_SYS_NET", "/sys/class/net"), dev)):
            die("Cannot find device \"%s\"" % dev, 1)
        lst = addrs.setdefault(dev, [])
        if args[1] == "add":
            if a in lst:
                die("RTNETLINK answers: File exists", 2)
            lst.append(a)
        else:
            if a not in lst:
                die("RTNETLINK answers: Cannot assign requested address", 2)
            lst.remove(a)
        save(st)
        return
    if args[:4] == ["-o", "-4", "addr", "show"] and "dev" in args:
        dev = args[args.index("dev") + 1]
        for a in addrs.get(dev, []):
            print(f"30: {dev}    inet {a} scope global {dev}\\       valid_lft forever preferred_lft forever")
        return
    if args[:4] == ["-o", "-4", "addr", "show"]:
        lines = [(1, "lo", "127.0.0.1/8"), (3, "wlan0", "192.168.3.242/24"), (5, "br0", "169.254.7.254/16"), (8, "docker0", "172.17.0.1/16")]
        idx = 20
        for name, n in st["nets"].items():
            if not n["active"]:
                continue
            root = ET.fromstring(n["xml"])
            ip = root.find("ip")
            if ip is not None:
                pfx = ip.get("prefix") or str(sum(bin(int(o)).count("1") for o in ip.get("netmask").split(".")))
                lines.append((idx, root.find("bridge").get("name"), ip.get("address") + "/" + pfx))
                idx += 1
        for i, dev, a in lines:
            print(f"{i}: {dev}    inet {a} brd x scope global {dev}\\       valid_lft forever preferred_lft forever")
    elif args[:4] == ["-4", "route", "show", "default"]:
        print("default via 192.168.3.1 dev wlan0 proto dhcp src 192.168.3.242 metric 3003")
    elif args[0] == "link":
        pass
    else:
        die("unknown ip command")


def main():
    prog = os.path.basename(sys.argv[0])
    args = sys.argv[1:]
    with open(LOG_FILE, "a") as f:
        f.write(prog + " " + " ".join(args) + "\n")
    st = load()
    {"virsh": virsh, "docker": docker, "ip": ipcmd}[prog](args, st)


if __name__ == "__main__":
    main()
