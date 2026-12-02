<template>
  <div class="qt">
    <!-- ================= List ================= -->
    <template v-if="!route.query.id">
      <PageHeader title="ใบเสนอราคา" subtitle="เสนอราคาสินค้าให้ลูกค้า พิมพ์ได้ และส่งให้ลูกค้าทาง LINE">
        <template v-if="!isExecutive" #primary>
          <button type="button" class="btn qt-green" @click="openCreate()">+ สร้างใบเสนอราคา</button>
        </template>
      </PageHeader>

      <div class="qt-filters">
        <select id="qt-status" v-model="statusFilter" class="input qt-status" aria-label="สถานะ">
          <option value="">ทุกสถานะ</option>
          <option value="active">ใช้งาน</option>
          <option value="expired">หมดอายุ</option>
          <option value="revoked">ยกเลิก</option>
        </select>
        <input
          id="qt-q"
          v-model="listFilter"
          class="input qt-q"
          type="search"
          placeholder="เลขที่ / ลูกค้า"
          autocomplete="off"
        />
      </div>

      <section class="card qt-table-card">
        <SkeletonBlock v-if="listLoading" variant="table" :rows="5" />
        <div v-else-if="!filteredQuotes.length" class="qt-empty">
          {{ allQuotes.length ? 'ไม่พบใบเสนอราคาที่ค้นหา' : 'ยังไม่มีใบเสนอราคา' }}
        </div>
        <table v-else class="qt-table">
          <thead>
            <tr>
              <th>เลขที่</th>
              <th>วันที่</th>
              <th>ลูกค้า</th>
              <th>ยืนราคาถึง</th>
              <th class="r">รายการ</th>
              <th class="r">ยอดรวม</th>
              <th>สถานะ</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="q in filteredQuotes" :key="q.id" @click="openQuote(q.id)">
              <td class="qt-no" data-label="เลขที่">{{ q.quote_no }}</td>
              <td class="nowrap" data-label="วันที่">
                {{ thaiDate(q.created_at) }} <span class="qt-dim">{{ hhmm(q.created_at) }}</span>
              </td>
              <td class="qt-cust" data-label="ลูกค้า">{{ q.customer_name }}</td>
              <td :class="['nowrap', { 'qt-late': q.status === 'expired' }]" data-label="ยืนราคาถึง">
                {{ thaiDate(q.valid_until) }}
              </td>
              <td class="r" data-label="รายการ">{{ q.items_count ?? '-' }}</td>
              <td class="r qt-amt" data-label="ยอดรวม">{{ money(q.total) }}</td>
              <td data-label="สถานะ">
                <span :class="['qt-badge', q.status]">{{ statusLabel(q.status) }}</span>
              </td>
              <td class="r qt-open-cell">
                <button type="button" class="btn qt-sm" @click.stop="openQuote(q.id)">ดู / พิมพ์</button>
              </td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>

    <!-- ================= Document ================= -->
    <template v-else>
      <div class="qt-actions">
        <button type="button" class="btn" @click="router.push({ name: 'quotations' })">← กลับ</button>
        <template v-if="current">
          <a class="btn primary" :href="current.share_url" target="_blank" rel="noopener">🖨 พิมพ์ใบเสนอราคา</a>
          <template v-if="current.status === 'active'">
            <a class="btn qt-line" :href="lineShareUrl(current)" target="_blank" rel="noopener">ส่งทาง LINE</a>
            <button
              v-if="current.can_send_line && !isExecutive"
              type="button"
              class="btn"
              :disabled="sending"
              @click="sendLine"
            >
              {{ sending ? 'กำลังส่ง…' : 'ส่งเข้าแชทร้าน' }}
            </button>
            <button type="button" class="btn" @click="copyLink">คัดลอกลิงก์</button>
            <a class="btn" :href="current.share_url + '?size=80'" target="_blank" rel="noopener">ใบเล็ก 80mm</a>
          </template>
          <button v-if="!isExecutive" type="button" class="btn" @click="openCreate(current)">ทำซ้ำ</button>
          <button
            v-if="current.status === 'active' && !isExecutive"
            type="button"
            class="btn qt-cancel"
            @click="revoke"
          >
            ยกเลิก
          </button>
          <span v-else-if="current.status !== 'active'" :class="['qt-badge', current.status, 'qt-push']">{{
            statusLabel(current.status)
          }}</span>
        </template>
      </div>

      <SkeletonBlock v-if="!current" variant="card" />
      <article v-else class="card qt-doc">
        <header class="qt-doc-head">
          <div class="qt-doc-company">
            <img :src="current.company?.logo_url || '/favicon.svg'" alt="" class="qt-doc-logo" />
            <div>
              <div class="qt-doc-name">{{ current.company?.name || 'POPSTAR' }}</div>
              <div v-if="current.company?.address" class="qt-doc-sub">{{ current.company.address }}</div>
              <div v-if="current.company?.tax_id || current.company?.phone" class="qt-doc-sub">
                <template v-if="current.company.tax_id">เลขประจำตัวผู้เสียภาษี {{ current.company.tax_id }}</template>
                <template v-if="current.company.tax_id && current.company.phone"> · </template>
                <template v-if="current.company.phone">โทร {{ current.company.phone }}</template>
              </div>
            </div>
          </div>
          <div class="qt-doc-title">
            <h2>ใบเสนอราคา</h2>
            <div>
              เลขที่: <b>{{ current.quote_no }}</b>
            </div>
            <div>วันที่: {{ thaiDateLong(current.created_at) }}</div>
            <div>ยืนราคาถึง: {{ thaiDateLong(current.valid_until) }}</div>
          </div>
        </header>

        <div class="qt-doc-to">
          <div>
            <b>เรียน:</b> {{ current.customer_name
            }}<template v-if="current.erp_customer_code"> ({{ current.erp_customer_code }})</template>
          </div>
          <div v-if="current.customer_address" class="qt-doc-sub">{{ current.customer_address }}</div>
          <div v-if="current.customer_phone" class="qt-doc-sub">โทร {{ current.customer_phone }}</div>
          <div v-if="current.staff_name" class="qt-doc-sub">พนักงานขาย: {{ current.staff_name }}</div>
        </div>

        <div class="qt-doc-scroll">
          <table class="qt-doc-table">
            <thead>
              <tr>
                <th class="c">ลำดับ</th>
                <th>รหัส</th>
                <th>รายการ</th>
                <th>หน่วย</th>
                <th class="r">จำนวน</th>
                <th class="r">ราคา/หน่วย</th>
                <th class="r">จำนวนเงิน</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="it in current.items || []" :key="it.line_no">
                <td class="c">{{ it.line_no }}</td>
                <td class="b">{{ it.erp_product_code || '-' }}</td>
                <td>
                  {{ it.product_name }}
                  <div v-if="Number(it.line_discount)" class="qt-doc-sub">ส่วนลด {{ money(it.line_discount) }}</div>
                </td>
                <td>{{ it.unit || '-' }}</td>
                <td class="r">{{ money(it.qty) }}</td>
                <td class="r">{{ money(it.unit_price) }}</td>
                <td class="r b">{{ money(it.amount) }}</td>
              </tr>
            </tbody>
            <tfoot>
              <tr v-if="Number(current.discount)">
                <td colspan="6" class="r">ส่วนลดท้ายบิล</td>
                <td class="r">-{{ money(current.discount) }}</td>
              </tr>
              <tr class="qt-doc-total">
                <td colspan="6" class="r">รวมทั้งสิ้น (ราคานี้รวม VAT แล้ว)</td>
                <td class="r">฿{{ money(current.total) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>

        <p v-if="current.note" class="qt-doc-note">หมายเหตุ: {{ current.note }}</p>
        <p class="qt-doc-sub qt-doc-seen">
          {{ current.view_count ? `ลูกค้าเปิดดูลิงก์แล้ว ${current.view_count} ครั้ง` : 'ลูกค้ายังไม่เปิดดูลิงก์' }}
        </p>

        <div class="qt-doc-sign">
          <div><span></span>ผู้เสนอราคา</div>
          <div><span></span>ผู้อนุมัติสั่งซื้อ (ลูกค้า)</div>
        </div>
      </article>
    </template>

    <!-- ================= Create ================= -->
    <BaseModal :open="createOpen" title="สร้างใบเสนอราคา" max-width="900px" :dirty="isDirty" @close="createOpen = false">
      <!-- Product picker (replaces the form while choosing a product for one row) -->
      <div v-if="pickerRow !== null" class="qt-picker">
        <button type="button" class="qt-back" @click="closePicker">← กลับไปที่ใบเสนอราคา</button>
        <div class="qt-search">
          <span aria-hidden="true">🔍</span>
          <input
            id="qt-picker-q"
            ref="pickerInput"
            v-model="productSearch"
            class="input"
            type="text"
            placeholder="พิมพ์รหัส ชื่อสินค้า หรือบาร์โค้ด"
            autocomplete="off"
            enterkeyhint="search"
            @input="searchProducts"
          />
        </div>
        <div v-if="productLoading" class="qt-empty">กำลังค้นหา…</div>
        <div v-else-if="productSearch.trim() && !productResults.length" class="qt-empty">ไม่พบสินค้า ลองพิมพ์คำอื่น</div>
        <div v-else-if="!productSearch.trim()" class="qt-empty">พิมพ์อย่างน้อย 1 ตัวอักษรเพื่อค้นหาสินค้า</div>
        <div v-else class="qt-picker-list">
          <div v-for="p in productResults" :key="p.erp_product_code" class="qt-pick">
            <div class="qt-pick-info">
              <span class="qt-code">{{ codeOf(p) }}</span>
              <b>{{ p.product_name }}</b>
            </div>
            <div class="qt-pick-units">
              <button
                v-for="u in unitsOf(p)"
                :key="u.unit + u.price"
                type="button"
                class="qt-unit"
                @click="pickProduct(p, u)"
              >
                {{ u.unit }} <b>{{ money(u.price) }}</b>
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- Quotation form -->
      <div v-show="pickerRow === null" class="qt-form">
        <div class="qt-grid">
          <div class="qt-field qt-span-7 qt-combo">
            <label for="qt-cust">ลูกค้า (เลือกจากทะเบียน)</label>
            <div v-if="form.erp_customer_id" class="qt-chosen">
              <span
                ><span class="qt-code">{{ pickedCode }}</span> {{ form.customer_name }}</span
              >
              <button type="button" aria-label="ไม่ใช้ลูกค้านี้" @click="clearCustomer">✕</button>
            </div>
            <template v-else>
              <input
                id="qt-cust"
                v-model="customerSearch"
                class="input"
                type="text"
                placeholder="-- ไม่ระบุ / พิมพ์ชื่อหรือรหัสเพื่อค้นหา --"
                autocomplete="off"
                @input="searchCustomers"
              />
              <div v-if="customerSearch.trim()" class="qt-drop">
                <div v-if="customerLoading" class="qt-drop-hint">กำลังค้นหา…</div>
                <button v-for="c in customerResults" :key="c.id" type="button" @click="pickCustomer(c)">
                  <span class="qt-code">{{ c.erp_customer_code }}</span> {{ c.customer_name }}
                  <small v-if="c.phone || c.province">{{ [c.phone, c.province].filter(Boolean).join(' · ') }}</small>
                </button>
                <div v-if="!customerLoading && !customerResults.length" class="qt-drop-hint">
                  ไม่พบในทะเบียน ใส่ชื่อในช่องด้านล่างแทนได้
                </div>
              </div>
            </template>
          </div>
          <div class="qt-field qt-span-5">
            <label for="qt-valid">ยืนราคาถึง</label>
            <input
              id="qt-valid"
              v-model="form.valid_until"
              class="input"
              type="date"
              :min="dateAfter(1)"
              :max="dateAfter(90)"
            />
          </div>
          <div class="qt-field qt-span-6">
            <label for="qt-name">หรือชื่อลูกค้า (กรณียังไม่ลงทะเบียน)</label>
            <input
              id="qt-name"
              v-model="form.walk_in_name"
              class="input"
              type="text"
              maxlength="255"
              placeholder="เช่น ร้านต้มยำ ก.ไก่"
              :disabled="Boolean(form.erp_customer_id)"
            />
          </div>
          <div class="qt-field qt-span-6">
            <label for="qt-phone">เบอร์โทรลูกค้า (ถ้ามี)</label>
            <input
              id="qt-phone"
              v-model="form.customer_phone"
              class="input"
              type="tel"
              inputmode="tel"
              maxlength="40"
            />
          </div>
        </div>

        <div class="qt-items-head">
          <h4>รายการสินค้า</h4>
          <button type="button" class="btn qt-sm" @click="addRow">+ เพิ่มรายการ</button>
        </div>
        <div class="qt-items">
          <div class="qt-items-row qt-items-th" aria-hidden="true">
            <span>สินค้า</span><span class="r">จำนวน</span><span class="r">ราคา/หน่วย</span><span class="r">รวม</span
            ><span></span>
          </div>
          <div v-for="(row, idx) in form.items" :key="row.key" class="qt-items-row">
            <button type="button" :class="['qt-product', { empty: !row.product_name }]" @click="openPicker(idx)">
              <template v-if="!row.product_name">🔍 ค้นหาและเลือกสินค้า</template>
              <template v-else>
                <span class="qt-code">{{ row.erp_product_code || '-' }}</span>
                <span class="qt-product-copy"
                  ><b>{{ row.product_name }}</b
                  ><small>{{ row.unit }}</small></span
                >
                <span class="qt-change">เปลี่ยน</span>
              </template>
            </button>
            <label class="qt-num">
              <span>จำนวน</span>
              <input
                :id="`qt-qty-${row.key}`"
                v-model.number="row.qty"
                class="input"
                type="number"
                min="0.001"
                step="any"
                inputmode="decimal"
                @focus="$event.target.select()"
              />
            </label>
            <label class="qt-num">
              <span>ราคา/หน่วย</span>
              <input
                :id="`qt-price-${row.key}`"
                v-model.number="row.unit_price"
                class="input"
                type="number"
                min="0"
                step="0.01"
                inputmode="decimal"
                @focus="$event.target.select()"
              />
            </label>
            <div class="qt-line-total"><span>รวม</span>{{ money(lineAmount(row)) }}</div>
            <button
              v-if="form.items.length > 1"
              type="button"
              class="qt-del"
              :aria-label="`ลบแถวที่ ${idx + 1}`"
              @click="form.items.splice(idx, 1)"
            >
              🗑
            </button>
            <span v-else></span>
          </div>
          <div class="qt-items-foot">
            <span>รวมทั้งสิ้น</span><b>{{ money(grandTotal) }}</b>
          </div>
        </div>

        <input
          id="qt-note"
          v-model="form.note"
          class="input qt-note"
          type="text"
          maxlength="1000"
          placeholder="หมายเหตุ / เงื่อนไข"
        />
      </div>

      <template v-if="pickerRow === null" #footer="{ requestClose }">
        <button type="button" class="btn qt-foot-btn" @click="requestClose">ยกเลิก</button>
        <button type="button" class="btn qt-green qt-foot-btn qt-foot-main" :disabled="saving" @click="save">
          {{ saving ? 'กำลังบันทึก…' : '✓ สร้างใบเสนอราคา' }}
        </button>
      </template>
    </BaseModal>
  </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useQuery } from '@tanstack/vue-query';
import PageHeader from '../../../shared/components/PageHeader.vue';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import BaseModal from '../../../shared/components/BaseModal.vue';
import { askConfirm, toast } from '../../../shared/composables/useUiStore.js';
import { crmGet, crmMutate, isExecutive, money } from '../composables/useCrmSession.js';

const route = useRoute();
const router = useRouter();

/* ---------------- List ---------------- */
const listFilter = ref('');
const statusFilter = ref('');
const {
  data: list,
  isLoading: listLoading,
  refetch,
} = useQuery({
  queryKey: ['crm-quotations'],
  queryFn: ({ signal }) => crmGet('/quotations', { signal }),
});
const allQuotes = computed(() => list.value?.quotations || []);
const filteredQuotes = computed(() => {
  const term = listFilter.value.trim().toLowerCase();
  return allQuotes.value.filter(
    (q) =>
      (!statusFilter.value || q.status === statusFilter.value) &&
      (!term || `${q.quote_no} ${q.customer_name}`.toLowerCase().includes(term))
  );
});
const openQuote = (id) => router.push({ name: 'quotations', query: { id } });

/* ---------------- Document ---------------- */
const current = ref(null);
const sending = ref(false);
watch(
  () => route.query.id,
  async (id) => {
    if (!id) return;
    if (current.value?.id !== Number(id)) current.value = null;
    try {
      const fresh = await crmGet(`/quotations/${id}`);
      if (route.query.id === id) current.value = fresh;
    } catch (e) {
      toast.error('เปิดใบเสนอราคาไม่สำเร็จ', e);
      router.replace({ name: 'quotations' });
    }
  },
  { immediate: true }
);

const isPhone = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent);

/**
 * Phones open the LINE app's share screen. On a PC that link only offers to
 * download LINE, so use LINE's web share page, which works in any browser.
 */
function lineShareUrl(q) {
  const text = `ใบเสนอราคา ${q.quote_no}\n${q.customer_name}\nยอดรวม ฿${money(q.total)}`;
  if (isPhone) return `https://line.me/R/share?text=${encodeURIComponent(`${text}\n${q.share_url}`)}`;
  return `https://social-plugins.line.me/lineit/share?url=${encodeURIComponent(q.share_url)}&text=${encodeURIComponent(text)}`;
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
  const ok = await askConfirm({
    title: `ยกเลิกใบเสนอราคา ${current.value.quote_no}?`,
    message: 'ลูกค้าจะเปิดลิงก์ใบนี้ไม่ได้อีก',
    confirmLabel: 'ยกเลิกใบนี้',
    tone: 'danger',
  });
  if (!ok) return;
  try {
    await crmMutate(`/quotations/${current.value.id}/revoke`, 'POST');
    current.value = { ...current.value, status: 'revoked' };
    refetch();
  } catch (e) {
    toast.error('ยกเลิกไม่สำเร็จ', e);
  }
}

/* ---------------- Create ---------------- */
const createOpen = ref(false);
const saving = ref(false);
let rowSeq = 0;
const blankRow = () => ({ key: ++rowSeq, erp_product_code: '', product_name: '', unit: '', qty: 1, unit_price: 0 });
const dateAfter = (days) => {
  const d = new Date();
  d.setDate(d.getDate() + days);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
const blankForm = () => ({
  erp_customer_id: null,
  customer_name: '',
  walk_in_name: '',
  customer_phone: '',
  valid_until: dateAfter(15),
  note: '',
  items: [blankRow()],
});
const form = ref(blankForm());
const pickedCode = ref('');
const isDirty = computed(() =>
  Boolean(form.value.erp_customer_id || form.value.walk_in_name.trim() || form.value.items.some((r) => r.product_name))
);

/* Product picker state (declared before openCreate, which resets it) */
const pickerRow = ref(null);
const pickerInput = ref(null);
const productSearch = ref('');
const productResults = ref([]);
const productLoading = ref(false);

/** Opens an empty form, or one copied from an existing quotation. */
function openCreate(source = null) {
  form.value = blankForm();
  pickedCode.value = '';
  customerSearch.value = '';
  customerResults.value = [];
  pickerRow.value = null;
  if (source) {
    if (source.erp_customer_id) {
      form.value.erp_customer_id = source.erp_customer_id;
      form.value.customer_name = source.customer_name;
      pickedCode.value = source.erp_customer_code || '';
    } else {
      form.value.walk_in_name = source.customer_name;
    }
    form.value.customer_phone = source.customer_phone || '';
    form.value.note = source.note || '';
    form.value.items = (source.items || []).map((it) => ({
      key: ++rowSeq,
      erp_product_code: it.erp_product_code || '',
      product_name: it.product_name,
      unit: it.unit || '',
      qty: Number(it.qty),
      unit_price: Number(it.unit_price),
    }));
    if (!form.value.items.length) form.value.items = [blankRow()];
  }
  createOpen.value = true;
}

const addRow = () => form.value.items.push(blankRow());
const lineAmount = (r) => Math.max(0, (Number(r.qty) || 0) * (Number(r.unit_price) || 0));
const grandTotal = computed(() => form.value.items.reduce((s, r) => s + lineAmount(r), 0));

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
  customerLoading
);
const searchCustomers = () => runCustomerSearch(customerSearch.value);
function pickCustomer(c) {
  form.value.erp_customer_id = c.id;
  form.value.customer_name = c.customer_name;
  if (!form.value.customer_phone) form.value.customer_phone = c.phone || '';
  pickedCode.value = c.erp_customer_code;
  customerSearch.value = '';
  customerResults.value = [];
}
function clearCustomer() {
  form.value.erp_customer_id = null;
  form.value.customer_name = '';
  pickedCode.value = '';
}

const runProductSearch = liveSearch(
  async (q) => {
    const res = await crmGet(`/product-catalog?q=${encodeURIComponent(q)}&per_page=20`);
    if (res?.grouped_products?.length) return res.grouped_products;
    // Fallback when the grouped catalogue is unavailable: one entry per price row.
    return (res?.products || []).map((p) => ({
      erp_product_code: `${p.erp_product_code}|${p.unit}`,
      product_name: p.product_name,
      small_unit: { unit: p.unit, price: Number(p.price) },
      large_unit: null,
      extra_units: [],
      _code: p.erp_product_code,
    }));
  },
  productResults,
  productLoading
);
const searchProducts = () => runProductSearch(productSearch.value);
const unitsOf = (p) => [p.small_unit, ...(p.extra_units || []), p.large_unit].filter((u) => u && u.unit);
const codeOf = (p) => p._code || p.erp_product_code;

async function openPicker(idx) {
  pickerRow.value = idx;
  await nextTick();
  pickerInput.value?.focus();
}
function closePicker() {
  pickerRow.value = null;
}
function pickProduct(p, u) {
  const row = form.value.items[pickerRow.value];
  Object.assign(row, {
    erp_product_code: codeOf(p),
    product_name: p.product_name,
    unit: u.unit,
    unit_price: Number(u.price),
  });
  closePicker();
}

async function save() {
  const name = form.value.erp_customer_id ? form.value.customer_name : form.value.walk_in_name.trim();
  const rows = form.value.items.filter((r) => r.product_name);
  if (!name) return toast.warning('กรุณาเลือกลูกค้าจากทะเบียน หรือพิมพ์ชื่อลูกค้า');
  if (!rows.length) return toast.warning('กรุณาเลือกสินค้าอย่างน้อย 1 รายการ');
  if (rows.some((r) => !(Number(r.qty) > 0))) return toast.warning('กรุณาใส่จำนวนสินค้าให้มากกว่า 0');

  const days = Math.round((new Date(form.value.valid_until) - new Date(dateAfter(0))) / 86400000);
  saving.value = true;
  try {
    const saved = await crmMutate('/quotations', 'POST', {
      erp_customer_id: form.value.erp_customer_id,
      customer_name: name,
      customer_phone: form.value.customer_phone || null,
      note: form.value.note || null,
      discount: 0,
      valid_days: Math.min(90, Math.max(1, days || 15)),
      items: rows.map((r) => ({
        erp_product_code: r.erp_product_code || null,
        product_name: r.product_name,
        unit: r.unit || null,
        qty: Number(r.qty),
        unit_price: Number(r.unit_price) || 0,
        line_discount: 0,
      })),
    });
    createOpen.value = false;
    current.value = saved;
    refetch();
    toast.success(`สร้างใบเสนอราคา ${saved.quote_no} แล้ว`);
    router.push({ name: 'quotations', query: { id: saved.id } });
  } catch (e) {
    toast.error('บันทึกไม่สำเร็จ', e);
  } finally {
    saving.value = false;
  }
}

/* ---------------- Formatting ---------------- */
const statusLabel = (s) => ({ active: 'ใช้งาน', expired: 'หมดอายุ', revoked: 'ยกเลิก' })[s] || s;
const thaiDate = (d) =>
  d ? new Date(d).toLocaleDateString('th-TH', { day: 'numeric', month: 'short', year: '2-digit' }) : '-';
const thaiDateLong = (d) =>
  d ? new Date(d).toLocaleDateString('th-TH', { day: 'numeric', month: 'short', year: 'numeric' }) : '-';
const hhmm = (d) => (d ? new Date(d).toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit' }) : '');
</script>

<style scoped>
.qt {
  display: grid;
  gap: 14px;
}
.r {
  text-align: right;
}
.c {
  text-align: center;
}
.b {
  font-weight: 600;
}
.nowrap {
  white-space: nowrap;
}
.qt-green {
  background: #16a34a;
  border-color: #16a34a;
  color: #fff;
}
.qt-green:hover:not(:disabled) {
  background: #15803d;
  border-color: #15803d;
  color: #fff;
}
.qt-sm {
  min-height: 34px;
  padding: 5px 12px;
  font-size: 13px;
}
.qt-code {
  display: inline-block;
  font-family: ui-monospace, Consolas, monospace;
  font-size: 12px;
  font-weight: 700;
  color: var(--blue);
  background: var(--blue-soft);
  border-radius: 6px;
  padding: 1px 6px;
  white-space: nowrap;
}
.qt-empty {
  text-align: center;
  color: var(--muted);
  padding: 36px 12px;
}
.qt-dim {
  color: var(--muted);
  font-size: 12px;
}

/* ---------- List ---------- */
.qt-filters {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}
.qt-status {
  width: 170px;
}
.qt-q {
  width: 240px;
}
.qt-table-card {
  padding: 0;
  overflow: hidden;
}
.qt-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 14px;
}
.qt-table th {
  text-align: left;
  font-size: 12.5px;
  font-weight: 600;
  color: var(--muted);
  background: #f8fafc;
  padding: 10px 12px;
  border-bottom: 1px solid var(--border);
  white-space: nowrap;
}
.qt-table th.r {
  text-align: right;
}
.qt-table td {
  padding: 10px 12px;
  border-bottom: 1px solid var(--border);
  vertical-align: middle;
}
.qt-table tbody tr {
  cursor: pointer;
}
.qt-table tbody tr:hover {
  background: var(--blue-soft);
}
.qt-no {
  font-weight: 700;
  color: var(--blue);
  white-space: nowrap;
}
.qt-amt {
  font-weight: 700;
  white-space: nowrap;
}
.qt-late {
  color: var(--red);
}
.qt-badge {
  display: inline-block;
  border-radius: 999px;
  padding: 3px 10px;
  font-size: 12px;
  font-weight: 700;
  white-space: nowrap;
}
.qt-badge.active {
  background: #fef3c7;
  color: #92400e;
}
.qt-badge.expired {
  background: #e5e7eb;
  color: #374151;
}
.qt-badge.revoked {
  background: #1f2937;
  color: #fff;
}

/* ---------- Document ---------- */
.qt-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}
.qt-actions a.btn {
  text-decoration: none;
}
.qt-line {
  background: #06c755;
  border-color: #06c755;
  color: #fff;
}
.qt-cancel,
.qt-push {
  margin-left: auto;
}
.qt-cancel {
  color: var(--red);
}
.qt-doc {
  max-width: 900px;
  width: 100%;
  margin: 0 auto;
  padding: 28px 32px;
  color: #0f172a;
}
.qt-doc-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 16px;
  border: 2px solid #0f172a;
  padding: 12px 14px;
}
.qt-doc-company {
  display: flex;
  gap: 12px;
  align-items: flex-start;
  min-width: 0;
}
.qt-doc-logo {
  max-width: 150px;
  max-height: 56px;
  object-fit: contain;
  flex: none;
}
.qt-doc-name {
  font-size: 17px;
  font-weight: 800;
  letter-spacing: 0.02em;
}
.qt-doc-sub {
  color: var(--muted);
  font-size: 12.5px;
  line-height: 1.5;
}
.qt-doc-title {
  text-align: right;
  font-size: 13px;
  line-height: 1.6;
  white-space: nowrap;
}
.qt-doc-title h2 {
  margin: 0 0 2px;
  font-size: 22px;
  font-weight: 800;
}
.qt-doc-to {
  padding: 14px 0 10px;
  border-bottom: 1px solid var(--border);
  font-size: 14px;
}
.qt-doc-scroll {
  overflow-x: auto;
}
.qt-doc-table {
  width: 100%;
  border-collapse: collapse;
  margin-top: 10px;
  font-size: 13.5px;
}
.qt-doc-table th {
  text-align: left;
  font-weight: 700;
  font-size: 12.5px;
  padding: 8px;
  border-top: 1px solid #0f172a;
  border-bottom: 1px solid #0f172a;
  white-space: nowrap;
}
.qt-doc-table th.r {
  text-align: right;
}
.qt-doc-table th.c {
  text-align: center;
}
.qt-doc-table td {
  padding: 8px;
  border-bottom: 1px solid var(--border);
  vertical-align: top;
}
.qt-doc-table tfoot td {
  border-bottom: 0;
  font-weight: 600;
}
.qt-doc-total td {
  border-top: 1px solid #0f172a;
  border-bottom: 2px solid #0f172a !important;
  font-weight: 800 !important;
  font-size: 15px;
}
.qt-doc-total td:last-child {
  color: #16a34a;
  font-size: 17px;
  white-space: nowrap;
}
.qt-doc-note {
  margin: 12px 0 0;
  font-size: 13.5px;
}
.qt-doc-seen {
  margin: 6px 0 0;
}
.qt-doc-sign {
  display: flex;
  justify-content: space-around;
  gap: 24px;
  margin-top: 56px;
  font-size: 13px;
  text-align: center;
}
.qt-doc-sign div {
  width: 40%;
}
.qt-doc-sign span {
  display: block;
  border-top: 1px dashed #64748b;
  margin-bottom: 6px;
}

/* ---------- Create form ---------- */
.qt-grid {
  display: grid;
  grid-template-columns: repeat(12, minmax(0, 1fr));
  gap: 12px;
}
.qt-span-7 {
  grid-column: span 7;
}
.qt-span-6 {
  grid-column: span 6;
}
.qt-span-5 {
  grid-column: span 5;
}
.qt-field {
  display: grid;
  gap: 4px;
  align-content: start;
}
.qt-field label {
  font-size: 12.5px;
  color: var(--muted);
}
.qt-field .input {
  width: 100%;
  min-height: 44px;
  font-size: 15px;
}
.qt-field .input:disabled {
  background: #f1f5f9;
  color: var(--muted);
}
.qt-combo {
  position: relative;
}
.qt-chosen {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-height: 44px;
  padding: 6px 6px 6px 12px;
  border: 1px solid #93c5fd;
  background: var(--blue-soft);
  border-radius: 10px;
  font-weight: 600;
}
.qt-chosen button {
  border: 0;
  background: none;
  width: 34px;
  height: 34px;
  cursor: pointer;
  color: var(--muted);
}
.qt-drop {
  position: absolute;
  z-index: 5;
  top: 100%;
  left: 0;
  right: 0;
  margin-top: 4px;
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 10px;
  box-shadow: 0 12px 30px rgba(15, 23, 42, 0.14);
  max-height: 280px;
  overflow-y: auto;
}
.qt-drop button {
  display: block;
  width: 100%;
  text-align: left;
  border: 0;
  border-bottom: 1px solid var(--border);
  background: none;
  padding: 10px 12px;
  font: inherit;
  cursor: pointer;
}
.qt-drop button:hover {
  background: var(--blue-soft);
}
.qt-drop small {
  display: block;
  color: var(--muted);
  font-size: 12px;
}
.qt-drop-hint {
  padding: 10px 12px;
  color: var(--muted);
  font-size: 13px;
}
.qt-items-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin: 18px 0 8px;
}
.qt-items-head h4 {
  margin: 0;
  font-size: 15px;
}
.qt-items {
  border: 1px solid var(--border);
  border-radius: 12px;
  overflow: hidden;
}
.qt-items-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 100px 120px 110px 40px;
  gap: 10px;
  align-items: center;
  padding: 10px 12px;
  border-bottom: 1px solid var(--border);
}
.qt-items-th {
  background: #f8fafc;
  font-size: 12.5px;
  font-weight: 600;
  color: var(--muted);
  padding: 8px 12px;
}
.qt-product {
  display: flex;
  align-items: center;
  gap: 10px;
  min-height: 48px;
  width: 100%;
  padding: 6px 10px;
  border: 1px solid var(--border);
  border-radius: 10px;
  background: #fff;
  font: inherit;
  text-align: left;
  cursor: pointer;
}
.qt-product.empty {
  justify-content: center;
  border-style: dashed;
  color: var(--blue);
  font-weight: 600;
}
.qt-product:hover {
  background: var(--blue-soft);
}
.qt-product-copy {
  display: grid;
  min-width: 0;
  flex: 1;
}
.qt-product-copy b {
  font-size: 14px;
  overflow-wrap: anywhere;
}
.qt-product-copy small {
  color: var(--muted);
  font-size: 12px;
}
.qt-change {
  color: var(--blue);
  font-size: 12.5px;
  font-weight: 600;
}
.qt-num span,
.qt-line-total span {
  display: none;
}
.qt-num .input {
  width: 100%;
  text-align: right;
  min-height: 40px;
  font-size: 15px;
}
.qt-line-total {
  text-align: right;
  font-weight: 700;
  white-space: nowrap;
}
.qt-del {
  border: 0;
  background: none;
  width: 36px;
  height: 36px;
  border-radius: 8px;
  cursor: pointer;
}
.qt-del:hover {
  background: #fee2e2;
}
.qt-items-foot {
  display: flex;
  justify-content: flex-end;
  gap: 28px;
  padding: 12px 62px 12px 12px;
  font-weight: 700;
  border-bottom: 2px solid #0f172a;
}
.qt-items-foot b {
  font-size: 17px;
}
.qt-note {
  width: 100%;
  margin-top: 14px;
  min-height: 44px;
  font-size: 15px;
}
.qt-foot-btn {
  min-height: 46px;
  padding: 10px 26px;
  font-size: 15px;
}
.qt-foot-main {
  padding: 10px 36px;
}

/* Product picker */
.qt-picker {
  display: grid;
  gap: 10px;
}
.qt-back {
  justify-self: start;
  border: 0;
  background: none;
  color: var(--blue);
  font: inherit;
  font-weight: 600;
  cursor: pointer;
  padding: 6px 0;
}
.qt-search {
  position: relative;
}
.qt-search span {
  position: absolute;
  left: 12px;
  top: 50%;
  transform: translateY(-50%);
  opacity: 0.6;
}
.qt-search .input {
  width: 100%;
  min-height: 48px;
  padding-left: 38px;
  font-size: 16px;
}
.qt-picker-list {
  display: grid;
  border: 1px solid var(--border);
  border-radius: 12px;
  max-height: 55vh;
  overflow-y: auto;
}
.qt-pick {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  padding: 10px 12px;
  border-bottom: 1px solid var(--border);
}
.qt-pick-info {
  display: grid;
  gap: 2px;
  justify-items: start;
  min-width: 0;
}
.qt-pick-info b {
  font-size: 14px;
  overflow-wrap: anywhere;
}
.qt-pick-units {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  justify-content: flex-end;
}
.qt-unit {
  border: 1px solid var(--blue);
  color: var(--blue);
  background: #fff;
  border-radius: 999px;
  padding: 7px 12px;
  min-height: 38px;
  font: inherit;
  font-size: 13px;
  cursor: pointer;
  white-space: nowrap;
}
.qt-unit:hover {
  background: var(--blue);
  color: #fff;
}

/* ---------- Phones & tablets ---------- */
@media (max-width: 760px) {
  .qt-status,
  .qt-q {
    flex: 1 1 140px;
    width: auto;
    min-height: 44px;
  }
  .qt-table thead {
    display: none;
  }
  .qt-table,
  .qt-table tbody,
  .qt-table td {
    display: block;
  }
  .qt-table tr {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: 2px 10px;
    padding: 12px 14px;
    border-bottom: 1px solid var(--border);
  }
  .qt-table td {
    padding: 0;
    border: 0;
  }
  .qt-table td[data-label='ลูกค้า'] {
    grid-column: 1;
    grid-row: 1;
    font-weight: 700;
    font-size: 15px;
  }
  .qt-table td[data-label='ยอดรวม'] {
    grid-column: 2;
    grid-row: 1;
  }
  .qt-table td[data-label='เลขที่'] {
    grid-column: 1;
    font-size: 12.5px;
  }
  .qt-table td[data-label='สถานะ'] {
    grid-column: 2;
    grid-row: 2;
    text-align: right;
  }
  .qt-table td[data-label='วันที่'],
  .qt-table td[data-label='ยืนราคาถึง'] {
    grid-column: 1;
    font-size: 12.5px;
    color: var(--muted);
  }
  .qt-table td[data-label='ยืนราคาถึง']::before {
    content: 'ยืนราคาถึง ';
  }
  .qt-table td[data-label='รายการ'],
  .qt-open-cell {
    display: none !important;
  }
  .qt-cancel,
  .qt-push {
    margin-left: 0;
  }
  .qt-actions > * {
    flex: 1 1 calc(50% - 8px);
  }
  .qt-doc {
    padding: 16px 14px;
  }
  .qt-doc-head {
    flex-direction: column;
  }
  .qt-doc-title {
    text-align: left;
  }

  .qt-span-7,
  .qt-span-6,
  .qt-span-5 {
    grid-column: 1 / -1;
  }
  .qt-items-th {
    display: none;
  }
  .qt-items-row {
    grid-template-columns: 1fr 1fr 40px;
    grid-template-areas: 'p p p' 'q u d' 't t t';
    gap: 8px;
  }
  .qt-product {
    grid-area: p;
  }
  .qt-items-row > .qt-num:nth-of-type(1) {
    grid-area: q;
  }
  .qt-items-row > .qt-num:nth-of-type(2) {
    grid-area: u;
  }
  .qt-del,
  .qt-items-row > span:last-child {
    grid-area: d;
    align-self: end;
  }
  .qt-line-total {
    grid-area: t;
    display: flex;
    justify-content: space-between;
  }
  .qt-num span,
  .qt-line-total span {
    display: block;
    font-size: 12px;
    color: var(--muted);
    font-weight: 400;
  }
  .qt-num {
    display: grid;
    gap: 2px;
  }
  .qt-items-foot {
    padding-right: 12px;
    justify-content: space-between;
  }
  .qt-pick {
    flex-direction: column;
    align-items: stretch;
  }
  .qt-pick-units {
    justify-content: flex-start;
  }
}
</style>
