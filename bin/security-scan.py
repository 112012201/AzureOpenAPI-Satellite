#!/usr/bin/env python3
"""WorkerFlow repository safety scan.

Scans every tracked file in the working tree for credentials/secrets and
security-impacting repository content. No third-party packages are required.
Exits 0 when clean and 1 when any high-confidence finding is present.
"""
import os
import re
import subprocess
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ALLOW_PLACEHOLDER = re.compile(
    r"(?i)(example|placeholder|changeme|change-me|your[-_ ]?(?:key|token|secret|password)|"
    r"dummy|fake|redacted|not[-_ ]?a[-_ ]?secret|^(?:test|testing|test[-_].*)$|"
    r"^x+$|^\*+$|^<[^>]+>$|^\$\{|^\{\{|^getenv|process\.env|os\.environ|"
    r"^empty$|^none$|^null$|^[-]{3,}$)"
)
CREDENTIAL_VALUE = re.compile(r"^[A-Za-z0-9_./+=\-]{12,}$")
REPEATED_VALUE = re.compile(r"(.)\1{7,}")

FORBIDDEN_FILES = [
    (re.compile(r"^conf/(?:config|cdn|media|bing|indexnow|tle-groups)\.php$"), "tracked local/config credential file"),
    (re.compile(r"^conf/cap\.env(?:\.|$)"), "Cap challenge secret file"),
    (re.compile(r"(?:^|/)\.env(?:\.[^/]+)?$"), "environment file"),
    (re.compile(r"(?:^|/)(?:id_rsa|id_dsa|id_ecdsa|id_ed25519)$"), "SSH private key"),
    (re.compile(r"\.(?:pem|key|p12|pfx|jks|keystore)$", re.I), "key/certificate material"),
    (re.compile(r"\.(?:tar\.gz|zip)$", re.I), "packaged repository artefact"),
    (re.compile(r"^assets/film/.+", re.I), "plaintext film media (must stay out of git)"),
    (re.compile(r"^assets/music/.+", re.I), "plaintext music media (must stay out of git)"),
    (re.compile(r"^SECURITY-AUDIT-.*\.md$", re.I), "security audit report"),
]
FORBIDDEN_EXCEPTIONS = {
    "assets/film/README.md",
    "assets/music/README.md",
}

SECRET_RULES = [
    ("private-key", re.compile(r"-----BEGIN (?:[A-Z0-9]+ )?PRIVATE KEY-----")),
    ("aws-access-key", re.compile(r"\b(?:AKIA|ASIA|AGPA|AIDA|AROA|AIPA|ANPA|ANVA)[A-Z0-9]{16}\b")),
    ("github-token", re.compile(r"\b(?:gh[pousr]_[A-Za-z0-9_]{36,82}|github_pat_[A-Za-z0-9_]{22,})\b")),
    ("slack-token", re.compile(r"\bxox[baprs]-[A-Za-z0-9-]{12,}\b")),
    ("stripe-live-key", re.compile(r"\b(?:sk|rk)_live_[A-Za-z0-9]{16,}\b")),
    ("google-api-key", re.compile(r"\bAIza[0-9A-Za-z_-]{35}\b")),
    ("openai-style-key", re.compile(r"\bsk-(?:proj-|ant-)?[A-Za-z0-9_-]{24,}\b")),
    ("tencent-secret-id", re.compile(r"\bAKID[A-Za-z0-9]{16,}\b")),
    ("jwt", re.compile(r"\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b")),
    ("basic-auth-url", re.compile(r"\b[a-z][a-z0-9+.-]*://[^/\s:@]+:[^/\s:@]+@[^\s/]+", re.I)),
    ("webhook-url", re.compile(r"https://(?:hooks\.slack\.com/services|discord(?:app)?\.com/api/webhooks)/[A-Za-z0-9/_-]+")),
]

ASSIGNMENT_RULES = [
    ("credential-assignment", re.compile(
        r"(?i)\b([A-Za-z0-9_.-]*(?:api[_-]?key|secret(?:[_-]?key)?|access[_-]?token|auth[_-]?token|"
        r"refresh[_-]?token|client[_-]?secret|private[_-]?key|password|passwd|token|credential)"
        r"[A-Za-z0-9_.-]*)\b\s*[:=]\s*['\"]([A-Za-z0-9_./+=\-]{12,})['\"]")),
    ("bearer-token", re.compile(r"(?i)\bBearer\s+([A-Za-z0-9._~+/=-]{20,})")),
]

WORKFLOW_RISK_RULES = [
    ("workflow-pull-request-target", re.compile(r"(?m)^\s*pull_request_target\s*:\s*$")),
    ("workflow-write-all", re.compile(r"(?m)^\s*permissions\s*:\s*write-all\s*$")),
    ("workflow-pipe-to-shell", re.compile(r"(?m)^.*\b(?:curl|wget)\b[^\n|]*\|\s*(?:ba|z|s)?sh\b")),
]


def tracked_files():
    proc = subprocess.run(["git", "-C", ROOT, "ls-files", "-z"], capture_output=True, check=True)
    return [p for p in proc.stdout.decode("utf-8", "replace").split("\0") if p]


def redact(value):
    value = str(value).strip()
    if len(value) <= 8:
        return "[redacted]"
    return value[:4] + "..." + value[-4:]


def line_number(text, offset):
    return text.count("\n", 0, offset) + 1


def scan_file(rel):
    findings = []
    for pattern, why in FORBIDDEN_FILES:
        if rel in FORBIDDEN_EXCEPTIONS:
            continue
        if pattern.search(rel):
            findings.append((rel, 0, "forbidden-file", why))
    path = os.path.join(ROOT, rel)
    try:
        if os.path.getsize(path) > 8 * 1024 * 1024:
            return findings
        raw = open(path, "rb").read()
    except OSError:
        return findings
    if b"\x00" in raw[:8192]:
        return findings
    text = raw.decode("utf-8", "replace")
    for rule, pattern in SECRET_RULES:
        for m in pattern.finditer(text):
            value = m.group(1) if m.groups() else m.group(0)
            findings.append((rel, line_number(text, m.start()), rule, redact(value)))
    for rule, pattern in ASSIGNMENT_RULES:
        for m in pattern.finditer(text):
            value = m.group(m.lastindex or 0)
            if rule == "credential-assignment":
                ident, value = m.group(1), m.group(2)
                if not CREDENTIAL_VALUE.match(value) or ALLOW_PLACEHOLDER.search(value) or REPEATED_VALUE.search(value):
                    continue
                findings.append((rel, line_number(text, m.start()), rule, ident + "=" + redact(value)))
            else:
                if ALLOW_PLACEHOLDER.search(value):
                    continue
                findings.append((rel, line_number(text, m.start()), rule, redact(value)))
    if rel.startswith(".github/workflows/") and rel.lower().endswith((".yml", ".yaml")):
        for rule, pattern in WORKFLOW_RISK_RULES:
            for m in pattern.finditer(text):
                findings.append((rel, line_number(text, m.start()), rule, "workflow security hazard"))
    return findings


def self_test():
    sample = "token = 'ghp_" + "A" * 36 + "'"
    cases = [
        (SECRET_RULES[1][1], "AKIA" + "B" * 16, True),
        (SECRET_RULES[2][1], sample, True),
        (SECRET_RULES[0][1], "-----BEGIN " + "OPENSSH PRIVATE KEY-----", True),
        (ASSIGNMENT_RULES[0][1], "api_key = '" + "AbCdEfGh1234567890" + "'", True),
        (ASSIGNMENT_RULES[0][1], "api_key = '" + "example1234567890" + "'", True),
    ]
    for pattern, value, expected in cases:
        if bool(pattern.search(value)) != expected:
            print("SELF-TEST FAILED: " + value[:12])
            return 1
    if ALLOW_PLACEHOLDER.search("example1234567890") is None:
        print("SELF-TEST FAILED: placeholder filter")
        return 1
    if REPEATED_VALUE.search("aaaaaaaaaaaaaaaa") is None:
        print("SELF-TEST FAILED: repeated-value filter")
        return 1
    print("WorkerFlow self-test passed")
    return 0


def main():
    if "--self-test" in sys.argv[1:]:
        return self_test()
    files = tracked_files()
    findings = []
    for rel in files:
        findings.extend(scan_file(rel))
    if findings:
        print("WorkerFlow security scan: FAILED (" + str(len(findings)) + " finding(s))" )
        seen = set()
        for rel, line, rule, detail in findings:
            key = (rel, line, rule)
            if key in seen:
                continue
            seen.add(key)
            where = rel + ((":" + str(line)) if line else "")
            print("  [" + rule + "] " + where + " \u2014 " + detail)
        return 1
    print("WorkerFlow security scan: OK (" + str(len(files)) + " tracked files scanned)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
