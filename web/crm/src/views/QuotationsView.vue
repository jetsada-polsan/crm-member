<template>
  <div class="qt">
    <PageHeader title="ใบเสนอราคา" subtitle="เลือกร้าน แตะสินค้า แล้วส่งให้ลูกค้าได้ทันที">
      <template #primary>
        <button v-if="mode !== 'create'" type="button" class="btn primary" @click="startNew">+ สร้างใบเสนอราคา</button>
        <button v-else type="button" class="btn" @click="mode = 'list'">กลับ</button>
      </template>
    </PageHeader>

    <!-- ========== Create ========== -->
    <div v-if="mode === 'create'" class="qt-create">
      <!-- Step 1: customer -->
      <section class="card qt-card">
        <div class="qt-step"><span>1</span>ลูกค้า</div>

        <div v-if="customerPicked" class="qt-picked">
          <div class="qt-picked-main">
            <b>{{ form.customer_name }}</b>
            <small>{{ pickedCode || 'ลูกค้าใหม่ (ยังไม่มีรหัส)' }}<template v-if="form.customer_phone"> · {{ form.customer_phone }}</template></small>
          </div>
          <button type="button" class="btn sm" @click="clearCustomer">เปลี่ยน</button>
        </div>

        <template v-else>
          <div class="qt-search">
            <i class="qt-search-ico" aria-hidden="true">🔍</i>
            <input
              id="qt-customer-search"
              ref="customerInput"
              v-model="customerSearch"
              class="input qt-search-input"
              placeholder="พิมพ์ชื่อร้าน รหัส หรือเบอร์โทร"
              autocomplete="off"
              @input="searchCustomers"
            />
            <span v-if="customerLoading" class="qt-spin" aria-label="กำลังค้นหา"></span>
          </div>
          <div v-if="customerSearch.trim()" class="qt-results">
            <button v-for="c in customerResults" :key="c.id" type="button" class="qt-result" @click="pickCustomer(c)">
              <b>{{ c.customer_name }}</b>
              <small>{{ c.erp_customer_code }}<template v-if="c.phone"> · {{ c.phone }}</template><template v-if="c.province"> · {{ c.province }}</template></small>
            </button>
            <div v-if="!customerLoading && !customerResults.length" class="qt-none">ไม่พบร้านในระบบ</div>
            <button type="button" class="qt-result qt-result-new" @click="useNewCustomer">
              <b>+ ใช้ “{{ customerSearch.trim() }}” เป็นลูกค้าใหม่</b>
              <small>สำหรับร้านที่ยังไม่มีรหัสลูกค้า</small>
            </button>
          </div>
        </template>
      </section>

      <!-- Step 2: products -->
      <section class="card qt-card">
        <div class="qt-step"><span>2</span>สินค้า <small v-if="form.items.length">({{ form.items.length }} รายการ)</small></div>

        <div class="qt-search">
          <i class="qt-search-ico" aria-hidden="true">🔍</i>
          <input
            id="qt-product-search"
            v-model="productSearch"
            class="input qt-search-input"
            placeholder="พิมพ์ชื่อสินค้า รหัส หรือบาร์โค้ด"
            autocomplete="off"
            @input="searchProducts"
          />
          <span v-if="productLoading" class="qt-spin" aria-label="กำลังค้นหา"></span>
        </div>

        <div v-if="productSearch.trim()" class="qt-products">
          <div v-for="p in productResults" :key="p.erp_product_code" class="qt-prod">
            <img v-if="p.image_url" :src="p.image_url" alt="" class="qt-prod-img" loading="lazy" />
            <div v-else class="qt-prod-img qt-prod-noimg">📦</div>
            <div class="qt-prod-body">
              <b class="qt-prod-name">{{ p.product_name }}</b>
              <small class="qt-muted">{{ p.erp_product_code }}</small>
              <div class="qt-units">
                <button
                  v-for="u in unitsOf(p)"
                  :key="u.unit + u.price"
                  type="button"
                  class="qt-unit"
                  :class="{ added: inCart(p, u) }"
                  @click="addProduct(p, u)"
                >
                  <span>{{ inCart(p, u) ? '✓ ' : '+ ' }}{{ u.unit }}</span>
                  <b>฿{{ money(u.price) }}</b>
                </button>
              </div>
            </div>
          </div>
          <div v-if="!productLoading && !productResults.length" class="qt-none">ไม่พบสินค้า ลองพิมพ์คำอื่น</div>
        </div>

        <!-- Cart -->
        <div v-if="form.items.length" class="qt-cart">
          <div v-for="(it, i) in form.items" :key="it.key" class="qt-line">
            <div class="qt-line-top">
              <div class="qt-line-name">
                <b>{{ it.product_name }}</b>
                <small class="qt-muted">{{ it.unit }} · ฿{{ money(it.unit_price) }}/{{ it.unit }}</small>
              </div>
              <button type="button" class="qt-x" :aria-label="`ลบ ${it.product_name}`" @click="form.items.splice(i, 1)">✕</button>
            </div>
            <div class="qt-line-bottom">
              <div class="qt-stepper">
                <button type="button" aria-label="ลดจำนวน" @click="it.qty = Math.max(1, (Number(it.qty) || 1) - 1)">−</button>
                <input :id="`qt-qty-${it.key}`" v-model.number="it.qty" type="number" min="1" step="1" inputmode="numeric" aria-label="จำนวน" />
                <button type="button" aria-label="เพิ่มจำนวน" @click="it.qty = (Number(it.qty) || 0) + 1">+</button>
              </div>
              <b class="qt-line-sum">฿{{ money(lineAmount(it)) }}</b>
            </div>
            <button v-if="!it.showPrice" type="button" class="qt-link" @click="it.showPrice = true">แก้ราคา / ให้ส่วนลด</button>
            <div v-else class="qt-price-edit">
              <label>ราคา/หน่วย<input :id="`qt-price-${it.key}`" v-model.number="it.unit_price" class="input" type="number" min="0" step="any" inputmode="decimal" /></label>
              <label>ส่วนลดรายการ (บาท)<input :id="`qt-disc-${it.key}`" v-model.number="it.line_discount" class="input" type="number" min="0" step="any" inputmode="decimal" /></label>
            </div>
          </div>
        </div>
        <div v-else-if="!productSearch.trim()" class="qt-none">ค้นหาแล้วแตะหน่วยที่ต้องการเพื่อเพิ่มสินค้า</div>
      </section>

      <!-- Step 3: extras -->
      <section v-if="form.items.length" class="card qt-card">
        <button v-if="!showExtras" type="button" class="qt-link" @click="showExtras = true">+ ส่วนลดท้ายบิล / หมายเหตุ / วันยืนราคา</button>
        <template v-else>
          <div class="qt-extras">
            <label>ส่วนลดท้ายบิล (บาท)<input id="qt-discount" v-model.number="form.discount" class="input" type="number" min="0" step="any" inputmode="decimal" /></label>
            <label>ยืนราคา (วัน)<input id="qt-valid" v-model.number="form.valid_days" class="input" type="number" min="1" max="90" /></label>
          </div>
          <label class="qt-note">หมายเหตุ<textarea id="qt-note" v-model="form.note" class="input" rows="2" placeholder="เงื่อนไขการส่ง การชำระเงิน ฯลฯ" /></label>
        </template>
      </section>

      <!-- Sticky total -->
      <div class="qt-bar">
        <div class="qt-bar-total">
          <small>{{ form.items.length }} รายการ · รวม VAT</small>
          <b>฿{{ money(grandTotal) }}</b>
        </div>
        <button type="button" class="btn primary qt-bar-btn" :disabled="saving || !canSave" @click="save">
          {{ saving ? 'กำลังบันทึก…' : saveHint }}
        </button>
      </div>
    </div>

    <!-- ========== Detail ========== -->
    <div v-else-if="mode === 'detail' && current" class="card qt-card">
      <div class="qt-detail-head">
        <div>
          <small class="qt-muted">{{ current.quote_no }}</small>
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
        <a class="btn qt-line-btn qt-wide" :href="lineShareUrl(current)" target="_blank" rel="noopener">ส่งทาง LINE</a>
        <a class="btn primary" :href="current.share_url" target="_blank" rel="noopener">พิมพ์ A4</a>
        <a class="btn" :href="current.share_url + '?size=80'" target="_blank" rel="noopener">ใบเล็ก 80mm</a>
        <button type="button" class="btn" @click="copyLink">คัดลอกลิงก์</button>
        <button v-if="current.can_send_line" type="button" class="btn" :disabled="sending" @click="sendLine">ส่งเข้าแชทร้าน (OA)</button>
        <button type="button" class="btn danger" @click="revoke">ยกเลิกลิงก์</button>
      </div>
      <button type="button" class="btn" @click="mode = 'list'">กลับไปรายการ</button>
    </div>

    <!-- ========== List ========== -->
    <div v-else class="card qt-card">
      <SkeletonBlock v-if="listLoading" variant="table" :rows="4" />
      <div v-else-if="!(list?.quotations || []).length" class="qt-none">
        ยังไม่มีใบเสนอราคา
        <button type="button" class="btn primary" style="margin-top: 10px" @click="startNew">+ สร้างใบแรก</button>
      </div>
      <button v-for="q in list?.quotations || []" :key="q.id" type="button" class="qt-row" @click="openQuote(q.id)">
        <div>
          <b>{{ q.customer_name }}</b>
          <small class="qt-muted">{{ q.quote_no }} · {{ thaiDate(q.created_at) }} · {{ q.view_count ? `เปิดดู ${q.view_count}` : 'ยังไม่เปิดดู' }}</small>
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
import { computed, nextTick, ref } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import PageHeader from '../../../shared/components/PageHeader.vue';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import { askConfirm, toast } from '../../../shared/composables/useUiStore.js';
import { crmGet, crmMutate, money } from '../composables/useCrmSession.js';

const mode = ref('list');
const current = ref(null);
const saving = ref(false);
const sending = ref(false);
const showExtras = ref(false);

const { data: list, isLoading: listLoading, refetch } = useQuery({
  queryKey: ['crm-quotations'],
  queryFn: ({ signal }) => crmGet('/quotations', { signal }),
});

const blankForm = () => ({ erp_customer_id: null, customer_name: '', customer_phone: '', discount: 0, valid_days: 7, note: '', items: [] });
const form = ref(blankForm());
const pickedCode = ref('');
const customerPicked = ref(false);
const customerInput = ref(null);

/**
 * Debounced search that ignores replies to superseded keystrokes, so a slow
 * earlier response can never overwrite the results for what is typed now.
 */
function liveSearch(fetcher, results, loading) {
  let timer;
  let seq = 0;
  return (term) => {
    clearTimeout(timer);
    const q = term.trim();
    const mine = ++seq;
    if (!q) {
      results.value = [];
      loading.value = false;
      return;
    }
    loading.value = true;
    timer = setTimeout(async () => {
      try {
        const rows = await fetcher(q);
        if (mine === seq) results.value = rows;
      } catch {
        if (mine === seq) results.value = [];
      } finally {
        if (mine === seq) loading.value = false;
      }
    }, 250);
  };
}

const customerSearch = ref('');
const customerResults = ref([]);
const customerLoading = ref(false);
const runCustomerSearch = liveSearch(
  async (q) => {
    const res = await crmGet(`/customers?q=${encodeURIComponent(q)}&per_page=10`);
    return (Array.isArray(res) ? res : res?.data || []).slice(0, 10);
  },
  customerResults,
  customerLoading,
);
const searchCustomers = () => runCustomerSearch(customerSearch.value);

const productSearch = ref('');
const productResults = ref([]);
const productLoading = ref(false);
const runProductSearch = liveSearch(
  async (q) => {
    const res = await crmGet(`/product-catalog?q=${encodeURIComponent(q)}&per_page=20`);
    if (res?.grouped_products?.length) return res.grouped_products;
    // Fallback when the grouped catalogue is unavailable: one card per price row.
    return (res?.products || []).map((p) => ({
      erp_product_code: `${p.erp_product_code}|${p.unit}`,
      product_name: p.product_name,
      image_url: null,
      small_unit: { unit: p.unit, price: Number(p.price) },
      large_unit: null,
      extra_units: [],
      _code: p.erp_product_code,
    }));
  },
  productResults,
  productLoading,
);
const searchProducts = () => runProductSearch(productSearch.value);

const unitsOf = (p) => [p.small_unit, ...(p.extra_units || []), p.large_unit].filter((u) => u && u.unit);
const codeOf = (p) => p._code || p.erp_product_code;
const itemKey = (p, u) => `${codeOf(p)}|${u.unit}|${u.price}`;
const inCart = (p, u) => form.value.items.some((it) => it.key === itemKey(p, u));

function pickCustomer(c) {
  form.value.erp_customer_id = c.id;
  form.value.customer_name = c.customer_name;
  form.value.customer_phone = c.phone || '';
  pickedCode.value = c.erp_customer_code;
  customerPicked.value = true;
  customerSearch.value = '';
  customerResults.value = [];
}

function useNewCustomer() {
  form.value.erp_customer_id = null;
  form.value.customer_name = customerSearch.value.trim();
  pickedCode.value = '';
  customerPicked.value = true;
  customerSearch.value = '';
  customerResults.value = [];
}

async function clearCustomer() {
  form.value.erp_customer_id = null;
  form.value.customer_name = '';
  form.value.customer_phone = '';
  pickedCode.value = '';
  customerPicked.value = false;
  await nextTick();
  customerInput.value?.focus();
}

function addProduct(p, u) {
  const key = itemKey(p, u);
  const existing = form.value.items.find((it) => it.key === key);
  if (existing) {
    existing.qty = (Number(existing.qty) || 0) + 1;
  } else {
    form.value.items.push({
      key,
      erp_product_code: codeOf(p),
      product_name: p.product_name,
      unit: u.unit,
      qty: 1,
      unit_price: Number(u.price),
      line_discount: 0,
      showPrice: false,
    });
  }
  toast.success(`เพิ่ม ${p.product_name} (${u.unit})`);
}

const lineAmount = (it) => Math.max(0, (Number(it.qty) || 0) * (Number(it.unit_price) || 0) - (Number(it.line_discount) || 0));
const grandTotal = computed(() =>
  Math.max(0, form.value.items.reduce((s, it) => s + lineAmount(it), 0) - (Number(form.value.discount) || 0)),
);
const canSave = computed(
  () => customerPicked.value && form.value.customer_name.trim() && form.value.items.length && form.value.items.every((it) => Number(it.qty) > 0),
);
const saveHint = computed(() => {
  if (!customerPicked.value) return 'เลือกลูกค้าก่อน';
  if (!form.value.items.length) return 'เพิ่มสินค้าก่อน';
  return 'บันทึกและส่ง';
});

function startNew() {
  form.value = blankForm();
  pickedCode.value = '';
  customerPicked.value = false;
  customerSearch.value = '';
  productSearch.value = '';
  customerResults.value = [];
  productResults.value = [];
  showExtras.value = false;
  mode.value = 'create';
  nextTick(() => customerInput.value?.focus());
}

async function save() {
  saving.value = true;
  try {
    const payload = {
      ...form.value,
      items: form.value.items.map(({ erp_product_code, product_name, unit, qty, unit_price, line_discount }) => ({
        erp_product_code,
        product_name,
        unit,
        qty,
        unit_price,
        line_discount: line_discount || 0,
      })),
    };
    current.value = await crmMutate('/quotations', 'POST', payload);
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
.qt-create { display: grid; gap: 12px; padding-bottom: 88px; }
.qt-card { padding: 16px; display: grid; gap: 12px; }
.qt-card h3 { margin: 0; }
.qt-step { display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: 16px; }
.qt-step span { display: inline-grid; place-items: center; width: 24px; height: 24px; border-radius: 50%; background: #2563eb; color: #fff; font-size: 13px; }
.qt-step small { font-weight: 400; color: var(--muted, #64748b); }
.qt-muted { color: var(--muted, #64748b); font-size: 12px; }
.qt-search { position: relative; }
.qt-search-ico { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); font-style: normal; font-size: 15px; opacity: .6; pointer-events: none; }
.qt-search-input { width: 100%; padding-left: 38px !important; font-size: 16px; min-height: 46px; }
.qt-spin { position: absolute; right: 12px; top: 50%; width: 16px; height: 16px; margin-top: -8px; border: 2px solid #cbd5e1; border-top-color: #2563eb; border-radius: 50%; animation: qtspin .7s linear infinite; }
@keyframes qtspin { to { transform: rotate(360deg); } }
.qt-results { display: grid; border: 1px solid var(--line, #e2e8f0); border-radius: 12px; overflow: hidden; }
.qt-result { display: grid; gap: 2px; text-align: left; padding: 12px 14px; background: none; border: 0; border-bottom: 1px solid var(--line, #e2e8f0); font: inherit; color: inherit; cursor: pointer; min-height: 52px; }
.qt-result:hover, .qt-result:focus-visible { background: var(--soft, #f1f5f9); }
.qt-result small { color: var(--muted, #64748b); font-size: 12px; }
.qt-result-new { background: var(--soft, #f8fafc); border-bottom: 0; }
.qt-result-new b { color: #2563eb; }
.qt-none { color: var(--muted, #64748b); text-align: center; padding: 14px; display: grid; justify-items: center; }
.qt-picked { display: flex; justify-content: space-between; align-items: center; gap: 10px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 12px; padding: 12px 14px; }
.qt-picked-main { display: grid; gap: 2px; min-width: 0; }
.qt-picked-main small { color: var(--muted, #64748b); font-size: 12px; }
.qt-products { display: grid; gap: 8px; max-height: 60vh; overflow-y: auto; }
.qt-prod { display: flex; gap: 12px; border: 1px solid var(--line, #e2e8f0); border-radius: 12px; padding: 10px; }
.qt-prod-img { width: 64px; height: 64px; flex: none; border-radius: 8px; object-fit: cover; background: #f1f5f9; }
.qt-prod-noimg { display: grid; place-items: center; font-size: 26px; }
.qt-prod-body { display: grid; gap: 4px; min-width: 0; flex: 1; }
.qt-prod-name { font-size: 14px; line-height: 1.35; }
.qt-units { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 2px; }
.qt-unit { display: inline-flex; gap: 6px; align-items: baseline; border: 1px solid #2563eb; color: #2563eb; background: #fff; border-radius: 999px; padding: 7px 12px; font: inherit; font-size: 13px; cursor: pointer; min-height: 36px; }
.qt-unit.added { background: #2563eb; color: #fff; }
.qt-cart { display: grid; gap: 8px; border-top: 1px dashed var(--line, #e2e8f0); padding-top: 12px; }
.qt-line { border: 1px solid var(--line, #e2e8f0); border-radius: 12px; padding: 10px 12px; display: grid; gap: 8px; }
.qt-line-top { display: flex; justify-content: space-between; gap: 8px; }
.qt-line-name { display: grid; gap: 2px; min-width: 0; }
.qt-x { border: 0; background: none; font-size: 16px; line-height: 1; cursor: pointer; color: #ef4444; padding: 4px; min-width: 32px; min-height: 32px; }
.qt-line-bottom { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
.qt-stepper { display: inline-flex; align-items: center; border: 1px solid var(--line, #cbd5e1); border-radius: 10px; overflow: hidden; }
.qt-stepper button { width: 40px; height: 40px; border: 0; background: var(--soft, #f1f5f9); font-size: 20px; cursor: pointer; color: inherit; }
.qt-stepper input { width: 56px; height: 40px; border: 0; text-align: center; font: inherit; font-size: 16px; font-weight: 700; background: transparent; color: inherit; }
.qt-line-sum { font-size: 16px; }
.qt-link { justify-self: start; border: 0; background: none; color: #2563eb; font: inherit; font-size: 13px; cursor: pointer; padding: 0; }
.qt-price-edit, .qt-extras { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.qt-price-edit label, .qt-extras label, .qt-note { display: grid; gap: 4px; font-size: 12px; color: var(--muted, #64748b); }
.qt-bar { position: sticky; bottom: 0; z-index: 5; display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 16px calc(12px + env(safe-area-inset-bottom, 0px)); background: var(--card, #fff); border: 1px solid var(--line, #e2e8f0); border-radius: 14px; box-shadow: 0 -4px 16px rgba(15, 23, 42, .08); }
.qt-bar-total { display: grid; }
.qt-bar-total small { color: var(--muted, #64748b); font-size: 12px; }
.qt-bar-total b { font-size: 22px; }
.qt-bar-btn { padding: 12px 20px; font-size: 16px; min-height: 48px; }
.qt-total { display: flex; justify-content: space-between; align-items: baseline; font-size: 15px; }
.qt-total b { font-size: 22px; }
.qt-detail-head { display: flex; justify-content: space-between; align-items: flex-start; }
.qt-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.qt-actions .btn { text-align: center; text-decoration: none; min-height: 44px; display: grid; place-items: center; }
.qt-wide { grid-column: 1 / -1; font-size: 16px; }
.qt-line-btn { background: #06c755 !important; color: #fff !important; border-color: #06c755 !important; }
.qt-row { display: flex; justify-content: space-between; align-items: center; gap: 8px; text-align: left; padding: 12px; background: none; border: 0; border-bottom: 1px solid var(--line, #e2e8f0); font: inherit; color: inherit; cursor: pointer; width: 100%; }
.qt-row small { display: block; }
.qt-row-right { text-align: right; display: grid; gap: 4px; justify-items: end; }
</style>
