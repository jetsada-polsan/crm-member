<template>
  <div class="qt">
    <PageHeader title="ใบเสนอราคา" subtitle="สร้างหน้างาน พิมพ์ หรือส่งลิงก์ให้ลูกค้าทาง LINE">
      <template #primary>
        <button v-if="mode !== 'create'" type="button" class="btn primary" @click="startNew">+ สร้างใบเสนอราคา</button>
        <button v-else type="button" class="btn" @click="mode = 'list'">กลับ</button>
      </template>
    </PageHeader>

    <!-- Create -->
    <div v-if="mode === 'create'" class="qt-stack">
      <div class="card qt-card">
        <h3>ลูกค้า</h3>
        <div v-if="form.erp_customer_id" class="qt-picked">
          <div>
            <b>{{ form.customer_name }}</b><small>{{ pickedCode }}</small>
          </div>
          <button type="button" class="btn sm" @click="clearCustomer">เปลี่ยน</button>
        </div>
        <template v-else>
          <input v-model="customerSearch" class="input" placeholder="ค้นชื่อร้าน รหัส หรือเบอร์โทร" @input="searchCustomers" />
          <div v-if="customerResults.length" class="qt-results">
            <button v-for="c in customerResults" :key="c.id" type="button" @click="pickCustomer(c)">
              <b>{{ c.customer_name }}</b><small>{{ c.erp_customer_code }} {{ c.phone || '' }}</small>
            </button>
          </div>
          <input v-model="form.customer_name" class="input" placeholder="หรือพิมพ์ชื่อลูกค้าใหม่" />
        </template>
        <input v-model="form.customer_phone" class="input" placeholder="เบอร์โทร (ถ้ามี)" inputmode="tel" />
      </div>

      <div class="card qt-card">
        <h3>สินค้า</h3>
        <input v-model="productSearch" class="input" placeholder="ค้นชื่อสินค้า รหัส หรือบาร์โค้ด" @input="searchProducts" />
        <div v-if="productResults.length" class="qt-results">
          <button v-for="p in productResults" :key="p.id" type="button" @click="addProduct(p)">
            <b>{{ p.product_name }}</b><small>{{ p.unit }} · ฿{{ money(p.price) }}</small>
          </button>
        </div>
        <div v-if="!form.items.length" class="qt-empty">ยังไม่มีสินค้า ค้นแล้วแตะเพื่อเพิ่ม</div>
        <div v-for="(it, i) in form.items" :key="i" class="qt-line">
          <div class="qt-line-head">
            <b>{{ it.product_name }}</b>
            <button type="button" class="qt-x" aria-label="ลบ" @click="form.items.splice(i, 1)">×</button>
          </div>
          <div class="qt-line-grid">
            <label>จำนวน ({{ it.unit || 'หน่วย' }})<input v-model.number="it.qty" class="input" type="number" min="0" step="any" inputmode="decimal" /></label>
            <label>ราคา/หน่วย<input v-model.number="it.unit_price" class="input" type="number" min="0" step="any" inputmode="decimal" /></label>
            <label>ส่วนลด<input v-model.number="it.line_discount" class="input" type="number" min="0" step="any" inputmode="decimal" /></label>
          </div>
          <div class="qt-line-sum">฿{{ money(lineAmount(it)) }}</div>
        </div>
      </div>

      <div class="card qt-card">
        <label>ส่วนลดท้ายบิล<input v-model.number="form.discount" class="input" type="number" min="0" step="any" inputmode="decimal" /></label>
        <label>ยืนราคา (วัน)<input v-model.number="form.valid_days" class="input" type="number" min="1" max="90" /></label>
        <label>หมายเหตุ<textarea v-model="form.note" class="input" rows="2" placeholder="เงื่อนไขการส่ง การชำระเงิน ฯลฯ" /></label>
        <div class="qt-total"><span>ยอดสุทธิ (รวม VAT)</span><b>฿{{ money(grandTotal) }}</b></div>
        <button type="button" class="btn primary qt-save" :disabled="saving || !canSave" @click="save">
          {{ saving ? 'กำลังบันทึก…' : 'บันทึกใบเสนอราคา' }}
        </button>
      </div>
    </div>

    <!-- Detail -->
    <div v-else-if="mode === 'detail' && current" class="card qt-card">
      <div class="qt-detail-head">
        <div>
          <small>{{ current.quote_no }}</small>
          <h3>{{ current.customer_name }}</h3>
        </div>
        <span :class="['tag', statusTag(current.status)]">{{ statusLabel(current.status) }}</span>
      </div>
      <div class="qt-total"><span>ยอดสุทธิ</span><b>฿{{ money(current.total) }}</b></div>
      <small class="qt-muted">
        ยืนราคาถึง {{ thaiDate(current.valid_until) }} ·
        {{ current.view_count ? `ลูกค้าเปิดดูแล้ว ${current.view_count} ครั้ง` : 'ลูกค้ายังไม่เปิดดู' }}
      </small>
      <div v-if="current.status === 'active'" class="qt-actions">
        <a class="btn primary" :href="current.share_url" target="_blank" rel="noopener">🖨️ พิมพ์ A4</a>
        <a class="btn" :href="current.share_url + '?size=80'" target="_blank" rel="noopener">🧾 ใบเล็ก 80mm</a>
        <a class="btn qt-line-btn" :href="lineShareUrl(current)" target="_blank" rel="noopener">แชร์ทาง LINE</a>
        <button type="button" class="btn" @click="copyLink">คัดลอกลิงก์</button>
        <button v-if="current.can_send_line" type="button" class="btn" :disabled="sending" @click="sendLine">
          ส่งเข้าแชทร้านผ่าน OA
        </button>
        <button type="button" class="btn danger" @click="revoke">ยกเลิกลิงก์</button>
      </div>
      <button type="button" class="btn" style="margin-top: 12px" @click="mode = 'list'">กลับไปรายการ</button>
    </div>

    <!-- List -->
    <div v-else class="card qt-card">
      <SkeletonBlock v-if="listLoading" variant="table" :rows="4" />
      <div v-else-if="!(list?.quotations || []).length" class="qt-empty">ยังไม่มีใบเสนอราคา</div>
      <button v-for="q in list?.quotations || []" :key="q.id" type="button" class="qt-row" @click="openQuote(q.id)">
        <div>
          <b>{{ q.customer_name }}</b>
          <small>{{ q.quote_no }} · {{ thaiDate(q.created_at) }} · {{ q.view_count ? `เปิดดู ${q.view_count}` : 'ยังไม่เปิดดู' }}</small>
        </div>
        <div class="qt-row-right">
          <b>฿{{ money(q.total) }}</b>
          <span :class="['tag', statusTag(q.status)]">{{ statusLabel(q.status) }}</span>
        </div>
      </button>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import PageHeader from '../../../shared/components/PageHeader.vue';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import { askConfirm, toast } from '../../../shared/composables/useUiStore.js';
import { crmGet, crmMutate, money } from '../composables/useCrmSession.js';

const mode = ref('list');
const current = ref(null);
const saving = ref(false);
const sending = ref(false);

const { data: list, isLoading: listLoading, refetch } = useQuery({
  queryKey: ['crm-quotations'],
  queryFn: ({ signal }) => crmGet('/quotations', { signal }),
});

const blankForm = () => ({ erp_customer_id: null, customer_name: '', customer_phone: '', discount: 0, valid_days: 7, note: '', items: [] });
const form = ref(blankForm());
const pickedCode = ref('');
const customerSearch = ref('');
const customerResults = ref([]);
const productSearch = ref('');
const productResults = ref([]);

function debounce(fn, ms = 300) {
  let t;
  return (...a) => {
    clearTimeout(t);
    t = setTimeout(() => fn(...a), ms);
  };
}

const searchCustomers = debounce(async () => {
  const q = customerSearch.value.trim();
  if (q.length < 2) {
    customerResults.value = [];
    return;
  }
  try {
    const res = await crmGet(`/customers?q=${encodeURIComponent(q)}&per_page=10`);
    customerResults.value = (res.data || res || []).slice(0, 10);
  } catch {
    customerResults.value = [];
  }
});

const searchProducts = debounce(async () => {
  const q = productSearch.value.trim();
  if (q.length < 2) {
    productResults.value = [];
    return;
  }
  try {
    const res = await crmGet(`/product-catalog?q=${encodeURIComponent(q)}&per_page=10`);
    productResults.value = (res.products || []).slice(0, 20);
  } catch {
    productResults.value = [];
  }
});

function pickCustomer(c) {
  form.value.erp_customer_id = c.id;
  form.value.customer_name = c.customer_name;
  form.value.customer_phone = c.phone || '';
  pickedCode.value = c.erp_customer_code;
  customerResults.value = [];
  customerSearch.value = '';
}

function clearCustomer() {
  form.value.erp_customer_id = null;
  form.value.customer_name = '';
  pickedCode.value = '';
}

function addProduct(p) {
  form.value.items.push({
    erp_product_code: p.erp_product_code,
    product_name: p.product_name,
    unit: p.unit,
    qty: 1,
    unit_price: Number(p.price),
    line_discount: 0,
  });
  productResults.value = [];
  productSearch.value = '';
}

const lineAmount = (it) => Math.max(0, (Number(it.qty) || 0) * (Number(it.unit_price) || 0) - (Number(it.line_discount) || 0));
const grandTotal = computed(() =>
  Math.max(0, form.value.items.reduce((s, it) => s + lineAmount(it), 0) - (Number(form.value.discount) || 0)),
);
const canSave = computed(() => form.value.customer_name.trim() && form.value.items.length && form.value.items.every((it) => it.qty > 0));

function startNew() {
  form.value = blankForm();
  pickedCode.value = '';
  mode.value = 'create';
}

async function save() {
  saving.value = true;
  try {
    current.value = await crmMutate('/quotations', 'POST', form.value);
    mode.value = 'detail';
    refetch();
    toast.success('บันทึกใบเสนอราคาแล้ว');
  } catch (e) {
    toast.error('บันทึกไม่สำเร็จ', e);
  } finally {
    saving.value = false;
  }
}

async function openQuote(id) {
  try {
    current.value = await crmGet(`/quotations/${id}`);
    mode.value = 'detail';
  } catch (e) {
    toast.error('เปิดไม่สำเร็จ', e);
  }
}

function lineShareUrl(q) {
  const text = `ใบเสนอราคา ${q.quote_no}\n${q.customer_name}\nยอดสุทธิ ฿${money(q.total)}\n${q.share_url}`;
  return `https://line.me/R/share?text=${encodeURIComponent(text)}`;
}

async function copyLink() {
  try {
    await navigator.clipboard.writeText(current.value.share_url);
    toast.success('คัดลอกลิงก์แล้ว');
  } catch {
    toast.info('ลิงก์', current.value.share_url);
  }
}

async function sendLine() {
  sending.value = true;
  try {
    await crmMutate(`/quotations/${current.value.id}/send-line`, 'POST');
    toast.success('ส่งเข้าแชท LINE ของร้านแล้ว');
  } catch (e) {
    toast.error('ส่งไม่สำเร็จ', e);
  } finally {
    sending.value = false;
  }
}

async function revoke() {
  if (!(await askConfirm({ title: 'ยกเลิกลิงก์นี้?', message: 'ลูกค้าจะเปิดใบเสนอราคานี้ไม่ได้อีก', confirmLabel: 'ยกเลิกลิงก์' }))) {
    return;
  }
  try {
    await crmMutate(`/quotations/${current.value.id}/revoke`, 'POST');
    current.value = { ...current.value, status: 'revoked' };
    refetch();
  } catch (e) {
    toast.error('ยกเลิกไม่สำเร็จ', e);
  }
}

const statusLabel = (s) => ({ active: 'ใช้งาน', expired: 'หมดอายุ', revoked: 'ยกเลิกแล้ว' })[s] || s;
const statusTag = (s) => ({ active: 'green', expired: 'orange', revoked: 'red' })[s] || 'blue';
const thaiDate = (d) => (d ? new Date(d).toLocaleDateString('th-TH', { day: 'numeric', month: 'short', year: '2-digit' }) : '');
</script>

<style scoped>
.qt-stack { display: grid; gap: 12px; }
.qt-card { padding: 16px; display: grid; gap: 10px; }
.qt-card h3 { margin: 0; }
.qt-card label { display: grid; gap: 4px; font-size: 13px; color: var(--muted, #64748b); }
.qt-results { display: grid; border: 1px solid var(--line, #e2e8f0); border-radius: 10px; overflow: hidden; max-height: 280px; overflow-y: auto; }
.qt-results button, .qt-row { display: flex; justify-content: space-between; align-items: center; gap: 8px; text-align: left; padding: 10px 12px; background: none; border: 0; border-bottom: 1px solid var(--line, #e2e8f0); font: inherit; color: inherit; cursor: pointer; width: 100%; }
.qt-results button { flex-direction: column; align-items: flex-start; }
.qt-results small, .qt-row small, .qt-picked small { display: block; color: var(--muted, #64748b); font-size: 12px; }
.qt-picked { display: flex; justify-content: space-between; align-items: center; background: var(--soft, #f1f5f9); border-radius: 10px; padding: 10px 12px; }
.qt-empty { color: var(--muted, #64748b); text-align: center; padding: 16px; }
.qt-line { border: 1px solid var(--line, #e2e8f0); border-radius: 10px; padding: 10px; display: grid; gap: 8px; }
.qt-line-head { display: flex; justify-content: space-between; gap: 8px; }
.qt-x { border: 0; background: none; font-size: 22px; line-height: 1; cursor: pointer; color: #ef4444; }
.qt-line-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
.qt-line-sum { text-align: right; font-weight: 700; }
.qt-total { display: flex; justify-content: space-between; align-items: baseline; font-size: 15px; }
.qt-total b { font-size: 22px; }
.qt-save { width: 100%; padding: 14px; font-size: 16px; }
.qt-detail-head { display: flex; justify-content: space-between; align-items: flex-start; }
.qt-muted { color: var(--muted, #64748b); }
.qt-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.qt-actions .btn { text-align: center; text-decoration: none; }
.qt-line-btn { background: #06c755 !important; color: #fff !important; border-color: #06c755 !important; }
.qt-row-right { text-align: right; display: grid; gap: 4px; justify-items: end; }
@media (max-width: 480px) { .qt-line-grid { grid-template-columns: 1fr 1fr; } }
</style>
