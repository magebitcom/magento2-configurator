"""Unit tests for compatibility.py. Run: python3 -m unittest discover -s .github/scripts"""

import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import compatibility  # noqa: E402

CI_YML = """
jobs:
  magento:
    strategy:
      matrix:
        include:
          - { magento: '2.4.9-latest', php: '8.5' }
          - { magento: '2.4.10-latest', php: '8.5' }
          - { magento: '2.4.6-latest', php: '8.2' }
"""

COMPOSER = {
    "require": {
        "php": ">=8.2",
        "magento/framework": ">=103.0.6",
        "symfony/yaml": "~6.0|~7.0|~8.0",
    }
}

README = """# Title

## Requirements

<!-- requirements:start -->
- **Magento Open Source / Adobe Commerce 2.4.7 – 2.4.9** (all currently non-EOL)
- **PHP 8.1 – 8.5** (the union supported across those Magento versions)
  <!-- requirements:end -->
- Magento's bundled ImportExport modules

## Compatibility

CI updates this table after every merge.

<!-- compatibility:start -->
| Magento | Patch tested | PHP | Compatible |
| --- | --- | --- | --- |
<!-- compatibility:end -->

## Next
"""

RESULTS = {
    "2.4.6-latest": {"line": "2.4.6-latest", "php": "8.2", "installed": "2.4.6-p15", "status": "success"},
    "2.4.9-latest": {"line": "2.4.9-latest", "php": "8.5", "installed": "2.4.9", "status": "failure"},
}


class ParseMatrixTest(unittest.TestCase):
    def test_reads_entries_sorted_by_version(self):
        self.assertEqual(
            compatibility.parse_matrix(CI_YML),
            [("2.4.6", "8.2"), ("2.4.9", "8.5"), ("2.4.10", "8.5")],
        )

    def test_fails_when_no_entry_matches(self):
        with self.assertRaises(compatibility.CompatibilityError):
            compatibility.parse_matrix("jobs:\n  magento:\n    strategy: {}\n")

    def test_fails_when_an_entry_has_another_shape(self):
        for entry in (
            "- { magento: '2.4.5-p5', php: '8.1' }",
            '- { magento: "2.4.5-latest", php: "8.1" }',
            "- { php: '8.1', magento: '2.4.5-latest' }",
        ):
            with self.subTest(entry=entry), self.assertRaises(compatibility.CompatibilityError):
                compatibility.parse_matrix(CI_YML + "          " + entry + "\n")


class CheckTest(unittest.TestCase):
    def check(self, require):
        composer = {"require": dict(COMPOSER["require"], **require)}
        return compatibility.check(composer, compatibility.parse_matrix(CI_YML))

    def test_passes_when_minimums_match_the_lowest_matrix_entry(self):
        self.assertEqual(self.check({}), [])

    def test_fails_when_magento_minimum_differs(self):
        errors = self.check({"magento/framework": ">=103.0.5"})
        self.assertEqual(len(errors), 1)
        self.assertIn("103.0.6", errors[0])

    def test_fails_when_php_minimum_differs(self):
        errors = self.check({"php": ">=8.1"})
        self.assertEqual(len(errors), 1)
        self.assertIn("8.2", errors[0])

    def test_fails_on_an_upper_limit(self):
        self.assertEqual(len(self.check({"php": ">=8.2 <8.6"})), 1)
        self.assertEqual(len(self.check({"magento/framework": ">=103.0.6 <103.0.10"})), 1)

    def test_fails_when_magento_framework_is_not_required(self):
        composer = {"require": {"php": ">=8.2"}}
        errors = compatibility.check(composer, compatibility.parse_matrix(CI_YML))
        self.assertEqual(len(errors), 1)
        self.assertIn("magento/framework", errors[0])


class RenderTest(unittest.TestCase):
    def render(self, results=RESULTS, readme=README):
        return compatibility.render(readme, compatibility.parse_matrix(CI_YML), results)

    def test_writes_one_row_per_matrix_line(self):
        self.assertIn(
            "<!-- compatibility:start -->\n\n"
            "| Magento | Patch tested | PHP | Compatible |\n"
            "| --- | --- | --- | --- |\n"
            "| 2.4.6 | 2.4.6-p15 | 8.2 | Yes |\n"
            "| 2.4.9 | 2.4.9 | 8.5 | No |\n"
            "| 2.4.10 | - | 8.5 | - |\n\n"
            "<!-- compatibility:end -->",
            self.render(),
        )

    def test_writes_requirements_and_keeps_the_end_marker_in_the_list(self):
        self.assertIn(
            "<!-- requirements:start -->\n"
            "- **Magento Open Source / Adobe Commerce 2.4.6 – 2.4.10** (see [Compatibility](#compatibility))\n"
            "- **PHP 8.2 – 8.5**\n"
            "  <!-- requirements:end -->\n"
            "- Magento's bundled ImportExport modules\n",
            self.render(),
        )

    def test_single_line_shows_no_range(self):
        out = compatibility.render(README, [("2.4.6", "8.2")], RESULTS)
        self.assertIn("Adobe Commerce 2.4.6** (see", out)
        self.assertIn("**PHP 8.2**\n", out)

    def test_leaves_text_outside_the_markers_alone(self):
        out = self.render()
        self.assertTrue(out.startswith("# Title\n\n## Requirements\n\n"))
        self.assertTrue(out.endswith("<!-- compatibility:end -->\n\n## Next\n"))
        self.assertIn("CI updates this table after every merge.\n\n<!-- compatibility:start -->", out)

    def test_is_stable_when_rendered_twice(self):
        once = self.render()
        self.assertEqual(self.render(readme=once), once)

    def test_line_never_tested_shows_dashes(self):
        out = self.render(results={})
        self.assertIn("| 2.4.6 | - | 8.2 | - |", out)
        self.assertNotIn("| Yes |", out)
        self.assertNotIn("| No |", out)

    def test_failure_before_magento_installed_is_no(self):
        results = {"2.4.6-latest": {"line": "2.4.6-latest", "php": "8.2", "installed": "", "status": "failure"}}
        out = compatibility.render(README, [("2.4.6", "8.2")], results)
        self.assertIn("| 2.4.6 | - | 8.2 | No |", out)

    def test_cancelled_job_keeps_the_previous_row(self):
        results = {"2.4.6-latest": {"line": "2.4.6-latest", "php": "8.2", "installed": "2.4.6-p16", "status": "cancelled"}}
        out = compatibility.render(self.with_previous_rows(), [("2.4.6", "8.2")], results)
        self.assertIn("| 2.4.6 | 2.4.6-p15 | 8.2 | Yes |", out)
        self.assertNotIn("2.4.6-p16", out)

    def test_missing_result_keeps_the_previous_row(self):
        out = compatibility.render(self.with_previous_rows(), [("2.4.6", "8.2"), ("2.4.7", "8.3")], {})
        self.assertIn("| 2.4.6 | 2.4.6-p15 | 8.2 | Yes |", out)
        self.assertIn("| 2.4.7 | 2.4.7-p10 | 8.3 | No |", out)

    def test_new_result_replaces_the_previous_row(self):
        results = {"2.4.7-latest": {"line": "2.4.7-latest", "php": "8.3", "installed": "2.4.7-p11", "status": "success"}}
        out = compatibility.render(self.with_previous_rows(), [("2.4.7", "8.3")], results)
        self.assertIn("| 2.4.7 | 2.4.7-p11 | 8.3 | Yes |", out)
        self.assertNotIn("2.4.7-p10", out)

    def with_previous_rows(self):
        return README.replace(
            "| --- | --- | --- | --- |\n",
            "| --- | --- | --- | --- |\n"
            "| 2.4.6 | 2.4.6-p15 | 8.2 | Yes |\n"
            "| 2.4.7 | 2.4.7-p10 | 8.3 | No |\n",
        )

    def test_fails_when_a_marker_is_missing(self):
        with self.assertRaises(compatibility.CompatibilityError):
            self.render(readme=README.replace("<!-- compatibility:end -->", ""))


class LoadResultsTest(unittest.TestCase):
    def test_missing_directory_gives_no_results(self):
        self.assertEqual(compatibility.load_results(Path("/nonexistent/compatibility-results")), {})

    def test_reads_every_json_file_by_line(self):
        with tempfile.TemporaryDirectory() as tmp:
            for name, result in RESULTS.items():
                Path(tmp, name + ".json").write_text(json.dumps(result))
            self.assertEqual(compatibility.load_results(Path(tmp)), RESULTS)


if __name__ == "__main__":
    unittest.main()
