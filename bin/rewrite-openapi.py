#!/usr/bin/env python3
"""One-off re-orchestration of openapi.yaml.

The document grew feature by feature: paths sit in the order they were written,
every operation describes its 200 but only some describe their failures, and the
parameter blocks repeat themselves. This script rewrites it into one shape:

  * paths grouped by tag (TLE, Catalogue, AMSAT, Observability, Consent, Admin,
    Legacy) instead of by the order features landed,
  * a standard problem+json body attached to every failure a route can actually
    produce (400 for a parameter route, 404 when the path carries a segment,
    503 when the route reads an upstream),
  * the `tags:` block reordered to match,
  * OifParam extended with the csv/xml encodings.

It is kept in `bin/` so the rewrite is reproducible, but after this pass
`openapi.yaml` is the source of truth again: edit the YAML, not the script.

Usage: python bin/rewrite-openapi.py openapi.yaml
"""

import io
import sys

import yaml

TAG_ORDER = ["TLE", "Catalogue", "AMSAT", "Observability", "Consent", "Admin", "Legacy"]

# 顺序即分组顺序：同一个 tag 的路径连在一起，legacy 殿后。
PATH_GROUP = {
    "/v1/tle": "TLE",
    "/v1/tle/{source}": "TLE",
    "/v1/satellites": "Catalogue",
    "/v1/transmitters": "Catalogue",
    "/v1/meta": "Observability",
    "/v1/health": "Observability",
    "/v1/health/live": "Observability",
    "/v1/health/ready": "Observability",
    "/v1/status": "Observability",
    "/v1/maintenance": "Observability",
    "/v1/consent/status": "Consent",
    "/v1/consent/verify-pow": "Consent",
    "/v1/admin/reload": "Admin",
}

PROBLEM_RESPONSE = {
    "description": "RFC 9457 problem document.",
    "content": {
        "application/problem+json": {
            "schema": {"$ref": "#/components/schemas/Problem"}
        }
    },
}

METHODS = ("get", "post", "put", "patch", "delete", "head", "options")


def problem(code, description):
    response = {
        "description": description,
        "content": PROBLEM_RESPONSE["content"],
    }
    return code, response


def group_of(path):
    if path in PATH_GROUP:
        return PATH_GROUP[path]
    if path.startswith("/v1/amsat"):
        return "AMSAT"
    return "Legacy"


def rewrite(document):
    paths = document.get("paths") or {}

    ordered_paths = {}
    for tag in TAG_ORDER:
        for path in sorted(paths):
            if group_of(path) != tag:
                continue
            item = paths[path]
            for method in METHODS:
                operation = item.get(method)
                if not isinstance(operation, dict):
                    continue
                operation.setdefault("tags", [tag])
                responses = operation.setdefault("responses", {})
                # 400：只要这个路由读查询参数，任何一个都可能被写错。
                has_parameters = bool(operation.get("parameters"))
                if has_parameters and "400" not in responses:
                    code, body = problem(
                        "400",
                        "A parameter is malformed or contradicts another one; the body is a "
                        "problem document naming the offending parameter.",
                    )
                    responses[code] = body
                # 404：路径里有 {source} 之类的片段。
                if "{" in path and "404" not in responses:
                    code, body = problem(
                        "404",
                        "The segment in the path does not name a known resource.",
                    )
                    responses[code] = body
                # 503：这些路由背后都有一个上游。
                reads_upstream = path.startswith("/v1/tle") or path in (
                    "/v1/satellites",
                    "/v1/transmitters",
                ) or path.startswith("/v1/amsat")
                if reads_upstream and "503" not in responses:
                    code, body = problem(
                        "503",
                        "The upstream behind this route is unavailable and no cached copy exists.",
                    )
                    responses[code] = body
                # 失败响应用的是 problem+json，不是 JSON 信封：显式写出来，
                # 免得读文档的人以为错误也带 meta。
                ordered_paths[path] = item
            if path not in ordered_paths:
                ordered_paths[path] = item

    document["paths"] = ordered_paths

    # tags 跟着路径顺序走，避免目录里 TLE 排第一、路径却从 AMSAT 开始。
    tags = document.get("tags") or []
    by_name = {tag.get("name"): tag for tag in tags if isinstance(tag, dict)}
    document["tags"] = [by_name[name] for name in TAG_ORDER if name in by_name] + [
        tag for tag in tags if tag.get("name") not in TAG_ORDER
    ]

    parameters = (document.get("components") or {}).get("parameters") or {}
    # 上一版把 OifParam / RawParam 写成了块标量（`OifParam: |` 后面跟一段 YAML 文本），
    # 那是一个字符串，不是参数对象 —— `$ref` 解析到它只会得到一个标量。这里把它们
    # 解析回真正的映射，顺带保证以后不会再悄悄退化成字符串。
    for name, value in list(parameters.items()):
        if isinstance(value, str):
            try:
                parsed = yaml.safe_load(value)
            except yaml.YAMLError:
                continue
            if isinstance(parsed, dict):
                parameters[name] = parsed

    oif = parameters.get("OifParam")
    if isinstance(oif, dict):
        schema = oif.setdefault("schema", {})
        enum = schema.setdefault("enum", [])
        for value in ("csv", "xml"):
            if value not in enum:
                enum.append(value)
        description = oif.get("description", "")
        if "| `csv`" not in description:
            description = description.rstrip() + (
                "\n| `csv` | OMM as CSV, header columns in CelesTrak's FORMAT=omm order |\n"
                "| `xml` | OMM as CCSDS XML (`<ndm><omm>`) |\n"
                "\n`json`, `omm`, `csv` and `xml` all describe the same elements; pick the\n"
                "encoding your client already parses. `?pretty=true` indents the JSON ones."
            )
            oif["description"] = description

    return document


def main(argv):
    path = argv[1] if len(argv) > 1 else "openapi.yaml"
    with io.open(path, encoding="utf-8") as handle:
        document = yaml.safe_load(handle)
    document = rewrite(document)

    def represent_str(dumper, data):
        style = "|" if "\n" in data else None
        return dumper.represent_scalar("tag:yaml.org,2002:str", data, style=style)

    yaml.add_representer(str, represent_str)
    text = yaml.dump(
        document,
        allow_unicode=True,
        sort_keys=False,
        default_flow_style=False,
        width=100,
        indent=2,
    )
    header = (
        "# HAM Service Network (Satellite) — OpenAPI 3.1 contract.\n"
        "#\n"
        "# Re-orchestrated once by bin/rewrite-openapi.py: paths are grouped by tag,\n"
        "# every route states the failures it can actually produce, and the parameter\n"
        "# blocks are shared. From here on this file is the source of truth — edit it,\n"
        "# do not re-run the script over it (it would re-apply the same grouping).\n"
    )
    with io.open(path, "w", encoding="utf-8", newline="\n") as handle:
        handle.write(header)
        handle.write(text)
    print("rewrote %s: %d paths" % (path, len(document["paths"])))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
