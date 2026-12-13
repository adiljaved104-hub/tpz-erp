#!/usr/bin/env python3
"""Fail closed before accepting a Staging deployment payload. Never provisions access."""
import hashlib,json,os,pwd,re,socket,stat,sys
from pathlib import Path
ROOT=Path('/usr/local/lib/tpz-staging-automation')
ACCOUNT='tpz-staging-deploy'
PROOFS=('host_identity','restricted_ssh','origin_protection','runtime_isolation','all_workers_scoped','producer_exclusion','shared_release_locks','exclusive_window_enforced','restricted_sudo','backup_verification','health_checks','recovery_validation','owner_activation_approved')

def require(value,reason):
 if not value:raise ValueError(reason)

def trusted(path):
 require(path.is_file() and not path.is_symlink() and path.resolve()==path,'unsafe_commissioning_file')
 for p in [path,*path.parents]:
  s=p.stat();require(s.st_uid==0 and not stat.S_IMODE(s.st_mode)&0o022,'untrusted_commissioning_file')
 return path

def verify(receipt,account,hostname,main_access,hashes):
 require(account==ACCOUNT,'dedicated_staging_identity_required')
 require(hostname=='srv1952424' and receipt.get('hostname')==hostname,'host_identity_changed')
 require(receipt.get('version')==1 and receipt.get('environment')=='staging','commissioning_environment_rejected')
 require(receipt.get('account')==ACCOUNT and receipt.get('app')=='/var/www/tpz-erp-staging','commissioning_identity_rejected')
 require(main_access is False,'main_access_must_be_denied')
 require(all(receipt.get('proofs',{}).get(p) is True for p in PROOFS),'commissioning_proof_missing')
 require(receipt.get('installed_sha256')==hashes,'installed_guard_drift')
 require(all(re.fullmatch('[a-f0-9]{64}',v) for v in hashes.values()),'guard_digest_invalid')

def main():
 require(os.geteuid()!=0,'receiver_must_be_unprivileged')
 account=pwd.getpwuid(os.geteuid()).pw_name
 require(account==ACCOUNT,'dedicated_staging_identity_required')
 receipt=json.loads(trusted(ROOT/'commissioned.json').read_text())
 names=('Receive-TpzStagingCI.sh','Apply-TpzRelease.sh','Runtime-TpzStaging.py','commissioning-check.py')
 hashes={name:hashlib.sha256(trusted(ROOT/name).read_bytes()).hexdigest() for name in names}
 # This checks the receiving identity, separately from the attested runtime
 # identity. Shared tpzadmin credentials can never satisfy this contract.
 main_path=Path('/var/www/tpz-erp-uat')
 main_access=any(os.access(p,mode) for p,mode in [(main_path,os.X_OK),(main_path/'.env',os.R_OK),(main_path/'bootstrap/cache/config.php',os.R_OK),(main_path/'artisan',os.W_OK)])
 verify(receipt,account,socket.gethostname().split('.')[0],main_access,hashes)
 print('STAGING_COMMISSIONING=VERIFIED')

if __name__=='__main__':
 try:main()
 except (ValueError,OSError,KeyError,json.JSONDecodeError):
  print('STAGING_COMMISSIONING=DENIED; inspect identity, isolation and installed acceptance receipt',file=sys.stderr);sys.exit(78)
