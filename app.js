const STORAGE_KEY = 'tabla-costos-v1';
const initialState = { materials: [], products: [], selectedProductId: null };
let state = loadState();

const money = value => new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(value) || 0);
const id = () => crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random()}`;
function loadState(){ try { return {...initialState, ...JSON.parse(localStorage.getItem(STORAGE_KEY) || '{}')}; } catch { return {...initialState}; } }
function save(){ localStorage.setItem(STORAGE_KEY, JSON.stringify(state)); render(); }
function exportData(){
  const payload = { project: 'LOTE1', version: 1, exportedAt: new Date().toISOString(), data: state };
  const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = 'LOTE1-database.json';
  link.click();
  URL.revokeObjectURL(url);
}
function importData(file){
  const reader = new FileReader();
  reader.onload = () => {
    try {
      const payload = JSON.parse(reader.result);
      if (payload.project !== 'LOTE1' || !payload.data || !Array.isArray(payload.data.materials) || !Array.isArray(payload.data.products)) throw new Error('invalid');
      state = {...initialState, ...payload.data};
      save();
      alert('Datos de LOTE1 importados correctamente.');
    } catch { alert('El archivo no es una base de datos válida de LOTE1.'); }
  };
  reader.readAsText(file);
}
function selectedProduct(){ return state.products.find(product => product.id === state.selectedProductId) || null; }
function productTotal(product){ return (product?.lines || []).reduce((sum,line) => sum + line.quantity * line.unitCost, 0); }
const routes = { stock: 'stock', almacen: 'almacen', costos: 'costos' };
function setView(view, updateHash = true){
  const activeView = routes[view] ? view : 'almacen';
  document.querySelectorAll('.side-link').forEach(link => {
    const active = link.dataset.view === activeView;
    link.classList.toggle('active', active);
    link.setAttribute('aria-current', active ? 'page' : 'false');
  });
  document.querySelectorAll('.tab-panel').forEach(panel => panel.classList.toggle('active', panel.id === routes[activeView]));
  const titles = { stock: 'Stock', almacen: 'Almacén', costos: 'Tabla de costos' };
  const subtitles = {
    stock: 'Consulta los materiales disponibles en el inventario.',
    almacen: 'Captura ingredientes, unidad y costo de compra.',
    costos: 'Agrupa ingredientes del almacén y calcula el costo de cada producto.'
  };
  document.querySelector('#pageTitle').textContent = titles[activeView];
  document.querySelector('#pageSubtitle').textContent = subtitles[activeView];
  document.title = `Lote 1 · ${titles[activeView]}`;
  if (updateHash && location.hash !== `#${activeView}`) history.pushState(null, '', `#${activeView}`);
}
function render(){
  document.querySelector('#materialCount').textContent = state.materials.length;
  document.querySelector('#productCount').textContent = state.products.length;
  document.querySelector('#totalCost').textContent = money(productTotal(selectedProduct()));
  const materialsBody = document.querySelector('#materialsBody');
  materialsBody.innerHTML = state.materials.length ? state.materials.map(material => `<tr><td>${escapeHtml(material.name)}</td><td>${material.unit}</td><td>${money(material.cost)}</td><td><button class="delete" data-delete-material="${material.id}">Eliminar</button></td></tr>`).join('') : '<tr><td colspan="4" class="muted">No hay materiales registrados.</td></tr>';
  document.querySelector('#stockBody').innerHTML = state.materials.length ? state.materials.map(material => `<tr><td>${escapeHtml(material.name)}</td><td>${material.unit}</td><td>${money(material.cost)}</td></tr>`).join('') : '<tr><td colspan="3" class="muted">No hay materiales registrados.</td></tr>';
  const select = document.querySelector('#productSelect');
  select.innerHTML = state.products.length ? state.products.map(product => `<option value="${product.id}">${escapeHtml(product.name)}</option>`).join('') : '<option value="">Sin productos</option>';
  if (state.selectedProductId && state.products.some(p => p.id === state.selectedProductId)) select.value = state.selectedProductId;
  const product = selectedProduct();
  document.querySelector('#emptyProduct').hidden = Boolean(product);
  document.querySelector('#costEditor').hidden = !product;
  if (!product) return;
  const lineMaterial = document.querySelector('#lineMaterial');
  lineMaterial.innerHTML = state.materials.length ? state.materials.map(material => `<option value="${material.id}">${escapeHtml(material.name)} — ${money(material.cost)}/${material.unit}</option>`).join('') : '<option value="">Sin materiales</option>';
  document.querySelector('#linesBody').innerHTML = product.lines.length ? product.lines.map((line,index) => `<tr><td>${escapeHtml(line.name)}</td><td>${line.quantity}</td><td>${line.unit}</td><td>${money(line.unitCost)}</td><td>${money(line.quantity * line.unitCost)}</td><td><button class="delete" data-delete-line="${index}">Eliminar</button></td></tr>`).join('') : '<tr><td colspan="6" class="muted">Agrega materiales a este producto.</td></tr>';
  document.querySelector('#editorTotal').textContent = money(productTotal(product));
}
function escapeHtml(value){ return String(value).replace(/[&<>'"]/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[char])); }

document.querySelector('#materialForm').addEventListener('submit', event => { event.preventDefault(); const name = document.querySelector('#materialName').value.trim(); const unit = document.querySelector('#materialUnit').value; const cost = Number(document.querySelector('#materialCost').value); if (!name || cost < 0) return; state.materials.push({id:id(), name, unit, cost}); event.target.reset(); save(); });
document.querySelector('#productForm').addEventListener('submit', event => { event.preventDefault(); const name = document.querySelector('#productName').value.trim(); if (!name) return; const product = {id:id(), name, lines:[]}; state.products.push(product); state.selectedProductId = product.id; event.target.reset(); save(); });
document.querySelector('#lineForm').addEventListener('submit', event => { event.preventDefault(); const product = selectedProduct(); const material = state.materials.find(item => item.id === document.querySelector('#lineMaterial').value); const quantity = Number(document.querySelector('#lineQuantity').value); if (!product || !material || quantity <= 0) return; product.lines.push({materialId:material.id, name:material.name, unit:material.unit, unitCost:material.cost, quantity}); document.querySelector('#lineQuantity').value = 1; save(); });
document.addEventListener('click', event => { const link = event.target.closest('[data-view]'); if (link) setView(link.dataset.view);
  if (event.target.id === 'exportData') exportData();
  const deleteMaterial = event.target.closest('[data-delete-material]'); if (deleteMaterial) { const materialId = deleteMaterial.dataset.deleteMaterial; state.materials = state.materials.filter(material => material.id !== materialId); state.products.forEach(product => product.lines = product.lines.filter(line => line.materialId !== materialId)); save(); }
  const deleteLine = event.target.closest('[data-delete-line]'); if (deleteLine) { const product = selectedProduct(); product.lines.splice(Number(deleteLine.dataset.deleteLine), 1); save(); }
  if (event.target.id === 'clearData' && confirm('¿Eliminar todos los materiales y productos guardados?')) { state = {...initialState}; save(); }
});
document.querySelector('#importData').addEventListener('change', event => { if (event.target.files[0]) importData(event.target.files[0]); event.target.value = ''; });
document.querySelector('#productSelect').addEventListener('change', event => { state.selectedProductId = event.target.value || null; save(); });
window.addEventListener('hashchange', () => setView(location.hash.slice(1), false));
render();
setView(location.hash.slice(1), false);
