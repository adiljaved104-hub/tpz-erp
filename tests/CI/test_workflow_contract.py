"""Required gate topology must not silently omit permanent regression owners."""
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[2]
WORKFLOWS = ROOT / '.github/workflows'


class WorkflowContractTest(unittest.TestCase):
    def test_required_gate_covers_every_called_workflow_and_does_not_filter_pr_paths(self):
        text = (WORKFLOWS / 'erp-ci.yml').read_text()
        self.assertIn('branches: [staging, main]', text)
        self.assertNotIn('    paths:', text)
        calls = re.findall(r'^  ([a-z-]+):\n    uses: \./(.+)$', text, re.M)
        self.assertEqual(len(calls), 13)
        self.assertIn(('issue-intelligence', '.github/workflows/issue-intelligence-qa.yml'), calls)
        needed = re.search(r'    needs: \[(.+)\]', text).group(1).split(', ')
        self.assertEqual(set(needed), {'release-validation'} | {name for name, _ in calls})
        self.assertIn("job['result'] != 'success'", text)
        self.assertIn("'Regression gate' || 'Manual regression result'", text)
        self.assertIn("'Release validation' || 'Manual release validation'", text)
        for _, filename in calls:
            called = (ROOT / filename).read_text()
            self.assertIn('  workflow_call:', called, filename)
            self.assertNotIn('  pull_request:', called, filename)
            self.assertNotIn('continue-on-error:', called, filename)
            self.assertNotRegex(called, r'ref: \$\{\{ github.event.pull_request.head')

    def test_historical_audits_are_opt_in_and_duplicates_have_no_pr_event(self):
        names = ['main-inventory-picture-integration-qa.yml', 'main-frontend-security-qa.yml',
                 'responsibility-b2-223-qa.yml', 'stock-product-level-qa.yml',
                 'stock-location-live-filter-qa.yml', 'dashboard-b74-qa.yml',
                 'zip-photo-main-qa.yml',
                 'pr296-main-release-compatibility.yml']
        for name in names:
            self.assertNotIn('  pull_request:', (WORKFLOWS / name).read_text())
        for p in (ROOT / 'scripts/ci/historical').glob('*.sh'):
            workflow = WORKFLOWS / (p.stem + '.yml')
            self.assertIn("if: github.event_name == 'workflow_dispatch' && inputs.historical_boundary",
                          workflow.read_text())

    def test_inventory_union_and_security_checks_are_permanent(self):
        text = (WORKFLOWS / 'product-picture-qa.yml').read_text()
        for name in ['Workspace209MysqlConcurrencyTest', 'StockTransferWorkflowTest',
                     'EmployeeOwnedInventoryTest', 'ProductPhotoBatchTest',
                     'ProductsListPhotoTest', 'FinancialAuthorizationTest', 'LastOwnerProtectionTest']:
            self.assertIn(name + '.php', text)
        self.assertIn('--fail-on-empty-test-suite', text)
        self.assertIn('node --test tests/Frontend/product-detail-picture.test.mjs', text)


if __name__ == '__main__':
    unittest.main()
