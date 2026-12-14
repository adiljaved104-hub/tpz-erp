import copy,importlib.util,unittest
from pathlib import Path
s=importlib.util.spec_from_file_location('commissioning',Path(__file__).parents[1]/'commissioning-check.py');m=importlib.util.module_from_spec(s);s.loader.exec_module(m)
class Commissioning(unittest.TestCase):
 def fixture(self):
  hashes={k:'a'*64 for k in ('receiver','apply','runtime')}
  return {'version':1,'hostname':'srv1952424','environment':'staging','account':m.ACCOUNT,'app':'/var/www/tpz-erp-staging','proofs':dict.fromkeys(m.PROOFS,True),'installed_sha256':hashes},hashes
 def test_verified_identity_and_evidence(self):
  r,h=self.fixture();m.verify(r,m.ACCOUNT,'srv1952424',False,h)
 def test_shared_owner_identity_rejected(self):
  r,h=self.fixture()
  with self.assertRaisesRegex(ValueError,'dedicated'):m.verify(r,'tpzadmin','srv1952424',False,h)
 def test_main_access_rejected(self):
  r,h=self.fixture()
  with self.assertRaisesRegex(ValueError,'main_access'):m.verify(r,m.ACCOUNT,'srv1952424',True,h)
 def test_every_missing_proof_denied(self):
  for key in m.PROOFS:
   with self.subTest(key=key):
    r,h=self.fixture();r['proofs'].pop(key)
    with self.assertRaisesRegex(ValueError,'proof_missing'):m.verify(r,m.ACCOUNT,'srv1952424',False,h)
 def test_drift_and_environment_denied(self):
  r,h=self.fixture();r['environment']='main'
  with self.assertRaises(ValueError):m.verify(r,m.ACCOUNT,'srv1952424',False,h)
  r,h=self.fixture();r['installed_sha256']={}
  with self.assertRaisesRegex(ValueError,'guard_drift'):m.verify(r,m.ACCOUNT,'srv1952424',False,h)
if __name__=='__main__':unittest.main()
