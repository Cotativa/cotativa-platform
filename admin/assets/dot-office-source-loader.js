/**
 * Dot Office — same-origin runtime bridge.
 *
 * Security boundary: the 3D visual engine is developed and QA-tested in
 * public repository Cotativa/cotativa-overture-worker/dot-office/, but the
 * authenticated Cotativa Admin executes only locally deployed, reviewed JS.
 * Do not fetch or execute untrusted GitHub/CDN JavaScript inside /admin.
 *
 * Public reference (QA passed on desktop/mobile): 413142951d1fb7fe1694da9aa18ec0b52531d694
 * This is provenance metadata, NOT a remote import or an integrity claim.
 */
const root=document.querySelector('[data-dot-office]');
const label=root?.querySelector('[data-dot-source-label]');

if(root)root.dataset.dotEngineSource='same-origin';
if(label)label.textContent='LOCAL · QA PÚBLICO';

try{
  await import('./dot-office-bootstrap.js?v=4.29.48-diorama');
  if(document.documentElement.dataset.cotativaOfficeEngine!=='3'||!window.DotOfficeEngine){
    throw new Error('O motor 3D não confirmou sua inicialização.');
  }
}catch(error){
  console.error('[Dot Office] Same-origin engine unavailable',error);
  if(root)root.dataset.dotEngineSource='local-error';
  if(label)label.textContent='3D INDISPONÍVEL';
  // The bootstrap shows a safe error state. The rest of the private Admin
  // (tasks, permissions, database and navigation) remains operational.
}
