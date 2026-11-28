import { existsSync, readFileSync } from 'node:fs';
import test from 'node:test';
import assert from 'node:assert/strict';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

test('kiosk Windows service uses Gyms Software-owned service host metadata', () => {
  const serviceHostRc = 'KS-Auto/KioskServiceDeployer/resources/service_host.rc';

  assert.equal(existsSync(new URL(`../../${serviceHostRc}`, import.meta.url)), true);

  const rc = read(serviceHostRc);
  assert.match(rc, /VALUE\s+"CompanyName",\s+"Gyms Software"/);
  assert.match(rc, /VALUE\s+"ProductName",\s+"Gym Kiosk Service Host"/);
});

test('kiosk service deployer registers the service host instead of NSSM', () => {
  const setup = read('KS-Auto/KioskServiceDeployer/src/SetupOrchestrator.cpp');
  const cmake = read('KS-Auto/KioskServiceDeployer/CMakeLists.txt');
  const productNames = read('KS-Auto/KioskServiceDeployer/src/ProductNames.h');

  assert.doesNotMatch(setup, /EnsureChocoPackageInstalled\("nssm"/);
  assert.doesNotMatch(setup, /nssm\s+install/i);
  assert.match(productNames, /kServiceHostExecutable\[\]\s+=\s+L"GymKioskServiceHost\.exe"/);
  assert.match(setup, /installDirectory_\) \/ product::kServiceHostExecutable/);
  assert.match(setup, /L"create "\s+\+ QuotePath\(serviceName\)/);
  assert.match(setup, /runWithAutoHeal\(L"sc\.exe",\s+createArgs/);
  assert.match(cmake, /add_executable\(GymKioskServiceHost/);
});
