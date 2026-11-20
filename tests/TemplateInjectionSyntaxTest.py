"""Check changed template JS with hostile values without executing template scripts.

Requires local PHP and Node. Existing template syntax limitations are compared
with HEAD; a new parser failure fails the check.
"""
import json
import re
import subprocess
from pathlib import Path

files = [f for f in subprocess.check_output(
    ["git", "diff", "--name-only", "-z"]).decode("utf-8").split("\0") if f.endswith(".html")]
batch = subprocess.check_output(["git", "cat-file", "--batch"], input=(
    "\n".join("HEAD:" + f for f in files) + "\n").encode()) if files else b""
originals = {}
offset = 0
for filename in files:
    end = batch.index(b"\n", offset)
    size = int(batch[offset:end].split()[-1])
    originals[filename] = batch[end + 1:end + 1 + size].decode("utf-8")
    offset = end + size + 2

fixture_php = r'''require getcwd().'/shared/InjectionSecurity.php';
$v="\"'><svg/onload=globalThis.injected=true></script>\\\n";
echo json_encode(['js'=>security_js_string($v),
 'html'=>htmlspecialchars($v,ENT_QUOTES,'UTF-8'),'nested'=>security_js_html($v)]);'''
encodings = json.loads(subprocess.check_output(["php", "-r", fixture_php]))
jobs = []
for filename in files:
    current = Path(filename).read_text(encoding="utf-8")
    for version, source in [("before", originals[filename]), ("after", current)]:
        for index, match in enumerate(re.finditer(
                r"<script\b[^>]*>([\s\S]*?)</script\s*>", source, re.I)):
            code = match[1]
            if not code.strip():
                continue

            def render(token):
                expression = token[0]
                if version == "after":
                    if "security_js_html" in expression:
                        return encodings["nested"]
                    if "security_js_string" in expression:
                        return encodings["js"]
                    if "htmlspecialchars" in expression:
                        return encodings["html"]
                return "0"

            code = re.sub(r"<\{[\s\S]*?\}>", render, code)
            code = re.sub(
                r"</?(?:volist|foreach|if|else|elseif|eq|neq|switch|case|default|for|empty|notempty)\b[^>]*>",
                "", code, flags=re.I)
            jobs.append(dict(file=filename, index=index, version=version, code=code))

node = r"""const fs=require('fs'),vm=require('vm');
const jobs=JSON.parse(fs.readFileSync(0,'utf8'));let failed=[];
for(const x of jobs){try{new vm.Script(x.code)}catch(e){failed.push({
file:x.file,index:x.index,version:x.version,error:e.message})}}
process.stdout.write(JSON.stringify({total:jobs.length,failed}));"""
result = json.loads(subprocess.run(["node", "-e", node], input=json.dumps(jobs),
    text=True, capture_output=True, check=True).stdout)
baseline = {(x["file"], x["index"]) for x in result["failed"] if x["version"] == "before"}
new_failures = [x for x in result["failed"] if x["version"] == "after"
                and (x["file"], x["index"]) not in baseline]
print(f"JS blocks checked: {result['total']}; baseline parser limitations: {len(baseline)}; new failures: {len(new_failures)}")
if new_failures:
    print(json.dumps(new_failures, ensure_ascii=False, indent=2))
    raise SystemExit(1)
