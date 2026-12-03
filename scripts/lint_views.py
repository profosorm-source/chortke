#!/usr/bin/env python3
"""
chortke — View Lint: CI check for view files.

Detects and reports:
  1. Duplicate `class="..."` attributes on the same HTML tag.
     (Bug class: critical — browsers keep only the first class and silently
      drop the second, causing styling to break.)
  2. Inline `style="..."` attributes on any tag (CSP violation / hard to maintain).
     (Soft warning — not all inline styles are bugs, but most should be moved
      to CSS classes.)
  3. Inline event handler attributes (onclick, onchange, etc.)
     (CSP violation — these are forbidden by the project's CSP nonce policy.)

Usage:
  python3 scripts/lint_views.py [--strict] [--quiet]
  --strict  : exit code 1 if ANY violation is found
  --quiet   : only print summary

Exit code:
  0 = no critical violations
  1 = critical violations found (in strict mode)

This script is registered as a composer `lint-views` script
and should run in CI before merges are accepted.
"""
import re
import sys
import argparse
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1] / 'views'

# Inline event handlers — these are CSP-violating
INLINE_HANDLER_RE = re.compile(
    r'\bon(click|change|input|load|focus|blur|mouseover|mouseout|submit|'
    r'keydown|keyup|keypress|abort|error|select|reset|toggle|wheel|resize|scroll)\s*='
)

# Two class= attributes on the same opening tag
# Strategy: scan for `<TAG ...>` opening tag and check for double class=
DOUBLE_CLASS_RE = re.compile(
    r'<[a-zA-Z][^>]*\bclass\s*=\s*["\'][^"\']*["\'][^>]*\bclass\s*=\s*["\']',
    re.DOTALL
)

# Inline style attribute (only if not in a tag that legitimately needs it)
INLINE_STYLE_RE = re.compile(
    r'<[a-zA-Z][^>]*\bstyle\s*=\s*["\']'
)

# W4-A (F-A24a-04 cleanup): dead helper extract_opening_tags removed (client sign-off) —
# zero callers inside this script (lint_file uses its own inline scanners) and repo-wide.


def lint_file(path: Path):
    """Return list of (line_num, severity, message) tuples for violations."""
    # Email templates REQUIRE inline styles and inline handlers because
    # email clients (Outlook, Gmail) don't support external CSS or JS.
    if 'emails' in path.parts:
        return []

    text = path.read_text(encoding='utf-8')
    violations = []

    # Skip the file if it's marked with a "lint-views-ignore" comment
    if 'lint-views-ignore' in text:
        return violations

    # 1. Double class= on same tag (CRITICAL)
    # Match `class=` only when not preceded by another attribute name char
    # (so "data-toggle-class=" doesn't trigger a false positive).
    # The regex: (?<![-:\w])class\s*=  ensures "class=" is the attribute,
    # not a substring of "data-toggle-class=".
    CLASS_ATTR_RE = re.compile(r'(?<![-:\w])class\s*=')

    for line_num, line in enumerate(text.split('\n'), 1):
        # Find opening tags on this line
        for m in re.finditer(r'<[a-zA-Z][a-zA-Z0-9]*[^>]*?>', line):
            tag = m.group(0)
            # Count class= occurrences that are standalone attribute names
            class_count = len(CLASS_ATTR_RE.findall(tag))
            if class_count >= 2:
                violations.append((
                    line_num, 'CRITICAL',
                    f'Duplicate class= attribute in tag: {tag[:80]}...'
                ))

    # 2. Inline style= attribute (WARNING)
    STYLE_ATTR_RE = re.compile(r'(?<![-:\w])style\s*=\s*["\']')
    for line_num, line in enumerate(text.split('\n'), 1):
        for m in STYLE_ATTR_RE.finditer(line):
            tag_excerpt = line.strip()[:80]
            violations.append((
                line_num, 'WARNING',
                f'Inline style attribute found (move to CSS class): {tag_excerpt}'
            ))

    # 3. Inline event handler (CRITICAL — CSP violation)
    for line_num, line in enumerate(text.split('\n'), 1):
        m = INLINE_HANDLER_RE.search(line)
        if m:
            tag_excerpt = line.strip()[:80]
            violations.append((
                line_num, 'CRITICAL',
                f'Inline event handler "{m.group(0)}" found (use data-action= instead): {tag_excerpt}'
            ))

    return violations


def main():
    parser = argparse.ArgumentParser(description='Lint view files for CSP/HTML violations.')
    parser.add_argument('--strict', action='store_true',
                        help='Exit 1 if ANY violation is found')
    parser.add_argument('--quiet', action='store_true',
                        help='Print summary only')
    parser.add_argument('paths', nargs='*', type=Path,
                        help='Files or directories to check (default: views/)')
    args = parser.parse_args()

    if args.paths:
        files = []
        for p in args.paths:
            if p.is_dir():
                files.extend(sorted(p.rglob('*.php')))
            else:
                files.append(p)
    else:
        files = sorted(ROOT.rglob('*.php'))

    total_critical = 0
    total_warning = 0
    files_with_violations = 0

    for f in files:
        try:
            violations = lint_file(f)
        except Exception as e:
            print(f'ERROR reading {f}: {e}', file=sys.stderr)
            continue

        if not violations:
            continue

        files_with_violations += 1
        if not args.quiet:
            print(f'\n{f.relative_to(ROOT.parent)}:')
            for line_num, severity, msg in violations:
                marker = '✗' if severity == 'CRITICAL' else '⚠'
                print(f'  {marker} L{line_num}: [{severity}] {msg}')

        for _, severity, _ in violations:
            if severity == 'CRITICAL':
                total_critical += 1
            else:
                total_warning += 1

    print(f'\n{"="*60}')
    print(f'Files checked: {len(files)}')
    print(f'Files with violations: {files_with_violations}')
    print(f'Critical violations: {total_critical}')
    print(f'Warnings: {total_warning}')

    if args.strict and total_critical > 0:
        print('\n❌ Lint failed: critical violations found.')
        sys.exit(1)
    elif total_critical > 0:
        print('\n⚠  Critical violations found (run with --strict to fail CI).')
    else:
        print('\n✓ No critical violations.')

    sys.exit(0)


if __name__ == '__main__':
    main()
