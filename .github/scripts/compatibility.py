#!/usr/bin/env python3
"""Keep composer.json and the README in line with the Magento matrix in ci.yml.

check   Fails when the lowest Magento line or the lowest PHP version of the matrix is not
        the minimum in composer.json, or when composer.json sets an upper limit on either.
render  Writes the README compatibility table and the Requirements range from the matrix
        and the result files the Magento jobs saved. A failed job shows "No"; a cancelled job
        or a line with no result keeps the row it had.

Only the `magento` job matrix is read. The PHP list of the `basic` job is written by hand
and is not compared.
"""

import argparse
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]

MATRIX_ENTRY = re.compile(
    r"^\s*-\s*\{\s*magento:\s*'(?P<line>\d+\.\d+\.\d+)-latest'\s*,\s*php:\s*'(?P<php>\d+\.\d+)'\s*\}\s*$",
    re.MULTILINE,
)
# Any `magento:` key with a value, whatever its shape; the job id `magento:` has none.
ANY_MATRIX_ENTRY = re.compile(r"^[ \t]*(?:-[ \t]*)?(?:\{[^}\n]*?)?\bmagento:[ \t]*\S", re.MULTILINE)
MINIMUM_ONLY = re.compile(r"^>=\s*(?P<version>\d+(?:\.\d+)*)$")
REQUIREMENTS = re.compile(
    r"(<!-- requirements:start -->\n)(.*?)(\n[ \t]*<!-- requirements:end -->)", re.DOTALL
)
COMPATIBILITY = re.compile(
    r"(<!-- compatibility:start -->\n)(.*?)(\n<!-- compatibility:end -->)", re.DOTALL
)


class CompatibilityError(Exception):
    pass


def version_key(version):
    return tuple(int(part) for part in version.split("."))


def parse_matrix(ci_yml):
    """Return the (Magento line, PHP) pairs of the matrix, oldest line first."""
    entries = [(m["line"], m["php"]) for m in MATRIX_ENTRY.finditer(ci_yml)]
    if not entries or len(entries) != len(ANY_MATRIX_ENTRY.findall(ci_yml)):
        raise CompatibilityError(
            "Every Magento matrix entry in ci.yml must read `- { magento: 'X.Y.Z-latest', php: 'A.B' }`"
        )
    return sorted(entries, key=lambda entry: version_key(entry[0]))


def framework_version(line):
    """Magento line 2.4.N ships magento/framework 103.0.N."""
    major, minor, patch = line.split(".")
    if (major, minor) != ("2", "4"):
        raise CompatibilityError(f"Magento {line}: only 2.4.x lines map to magento/framework 103.0.x")
    return f"103.0.{patch}"


def check(composer, matrix):
    """Return a list of mismatches between composer.json and the matrix (empty when fine)."""
    require = composer.get("require", {})
    lowest_line = matrix[0][0]
    lowest_php = min((php for _, php in matrix), key=version_key)
    expected = {
        "magento/framework": (framework_version(lowest_line), f"the lowest matrix line, Magento {lowest_line}"),
        "php": (lowest_php, "the lowest PHP version in the matrix"),
    }
    errors = []
    for package, (version, source) in expected.items():
        constraint = require.get(package)
        if constraint is None:
            errors.append(f"composer.json does not require {package}; expected \">={version}\" ({source})")
            continue
        match = MINIMUM_ONLY.match(constraint.strip())
        if match is None:
            errors.append(
                f"composer.json requires {package} \"{constraint}\"; expected a minimum only, \">={version}\" ({source})"
            )
        elif match["version"] != version:
            errors.append(
                f"composer.json requires {package} \"{constraint}\"; expected \">={version}\" ({source})"
            )
    return errors


def load_results(directory):
    """Read the result files the Magento jobs saved, keyed by matrix line ("2.4.6-latest")."""
    if not directory.is_dir():
        return {}
    results = {}
    for path in sorted(directory.glob("*.json")):
        result = json.loads(path.read_text())
        results[result["line"]] = result
    return results


def version_range(versions):
    lowest, highest = versions[0], versions[-1]
    return lowest if lowest == highest else f"{lowest} – {highest}"


def requirements_block(matrix):
    lines = [line for line, _ in matrix]
    phps = sorted({php for _, php in matrix}, key=version_key)
    return (
        f"- **Magento Open Source / Adobe Commerce {version_range(lines)}**"
        " (see [Compatibility](#compatibility))\n"
        f"- **PHP {version_range(phps)}**"
    )


def previous_rows(readme):
    """The table rows the README has now, by Magento line."""
    match = COMPATIBILITY.search(readme)
    rows = {}
    for row in (match[2].splitlines() if match else []):
        cells = [cell.strip() for cell in row.strip().strip("|").split("|")]
        if len(cells) == 4 and re.fullmatch(r"\d+\.\d+\.\d+", cells[0]):
            rows[cells[0]] = row.strip()
    return rows


def compatibility_block(matrix, results, previous):
    rows = [
        "| Magento | Patch tested | PHP | Compatible |",
        "| --- | --- | --- | --- |",
    ]
    for line, php in matrix:
        result = results.get(f"{line}-latest", {})
        status = result.get("status")
        if status in ("success", "failure"):
            installed = result.get("installed") or "-"
            compatible = "Yes" if status == "success" else "No"
            rows.append(f"| {line} | {installed} | {php} | {compatible} |")
        else:
            # A cancelled job or a lost runner tested nothing: keep the last real result.
            rows.append(previous.get(line, f"| {line} | - | {php} | - |"))
    return "\n" + "\n".join(rows) + "\n"


def replace_block(text, pattern, content, name):
    if pattern.search(text) is None:
        raise CompatibilityError(f"README.md: the {name}:start / {name}:end markers are missing")
    return pattern.sub(lambda m: m[1] + content + m[3], text, count=1)


def render(readme, matrix, results):
    readme = replace_block(readme, REQUIREMENTS, requirements_block(matrix), "requirements")
    block = compatibility_block(matrix, results, previous_rows(readme))
    return replace_block(readme, COMPATIBILITY, block, "compatibility")


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("command", choices=["check", "render"])
    parser.add_argument("--ci", type=Path, default=ROOT / ".github/workflows/ci.yml")
    parser.add_argument("--composer", type=Path, default=ROOT / "composer.json")
    parser.add_argument("--readme", type=Path, default=ROOT / "README.md")
    parser.add_argument("--results", type=Path, default=ROOT / "compatibility-results")
    args = parser.parse_args(argv)

    try:
        matrix = parse_matrix(args.ci.read_text())
        if args.command == "check":
            errors = check(json.loads(args.composer.read_text()), matrix)
            for error in errors:
                print(f"::error file=composer.json::{error}")
            return 1 if errors else 0

        readme = args.readme.read_text()
        updated = render(readme, matrix, load_results(args.results))
        if updated != readme:
            args.readme.write_text(updated)
            print("README.md updated")
        else:
            print("README.md unchanged")
        return 0
    except CompatibilityError as error:
        print(f"::error::{error}")
        return 1


if __name__ == "__main__":
    sys.exit(main())
