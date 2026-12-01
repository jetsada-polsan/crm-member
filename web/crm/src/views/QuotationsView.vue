<template>
  <div class="qt">
    <!-- ========== List ========== -->
    <template v-if="mode === 'list'">
      <PageHeader title="ใบเสนอราคา" subtitle="ออกใบเสนอราคาให้ร้าน แล้วส่งทาง LINE หรือพิมพ์ได้ทันที">
        <template v-if="!isExecutive" #primary>
          <button type="button" class="btn primary qt-new-btn" @click="startNew">+ สร้างใบเสนอราคา</button>
        </template>
      </PageHeader>

      <section class="card qt-panel">
        <div class="qt-list-tools">
          <div class="qt-search">
            <span class="qt-search-ico" aria-hidden="true">🔍</span>
            <input
              id="qt-list-search"
              v-model="listFilter"
              class="input qt-search-input"
              type="search"
              placeholder="ค้นหาชื่อร้าน หรือเลขที่ใบเสนอราคา"
              autocomplete="off"
            />
          </div>
          <div class="segmented-tabs qt-status-tabs" role="tablist" aria-label="สถานะ">
            <button
              v-for="s in STATUS_TABS"
              :key="s.id"
              type="button"
              role="tab"
              :aria-selected="statusFilter === s.id"
              :class="['btn', { primary: statusFilter === s.id }]"
              @click="statusFilter = s.id"
            >
              {{ s.label }} <small class="qt-count">{{ statusCount(s.id) }}</small>
            </button>
          </div>
        </div>

        <SkeletonBlock v-if="listLoading" variant="table" :rows="4" />

        <div v-else-if="!allQuotes.length" class="qt-empty">
          <div class="qt-empty-ico" aria-hidden="true">🧾</div>
          <b>ยังไม่มีใบเสนอราคา</b>
          <span>เลือกร้าน เลือกสินค้า แล้วกดบันทึก ใช้เวลาไม่ถึงนาที</span>
          <button v-if="!isExecutive" type="button" class="btn primary" @click="startNew">+ สร้างใบแรก</button>
        </div>

        <div v-else-if="!filteredQuotes.length" class="qt-empty">ไม่พบใบเสนอราคาที่ค้นหา</div>

        <div v-else class="qt-rows">
          <div class="qt-rows-head" aria-hidden="true">
            <span>ร้าน</span><span>เลขที่ / วันที่</span><span>ลูกค้าเปิดดู</span><span class="r">ยอดสุทธิ</span><span>สถานะ</span>
          </div>
          <button v-for="q in filteredQuotes" :key="q.id" type="button" class="qt-row" @click="openQuote(q.id)">
            <b class="qt-row-name">{{ q.customer_name }}</b>
            <span class="qt-row-meta"><span class="qt-docno">{{ q.quote_no }}</span> · {{ thaiDate(q.created_at) }}</span>
            <span :class="['qt-row-views', { seen: q.view_count }]">
              {{ q.view_count ? `เปิดดูแล้ว ${q.view_count} ครั้ง` : 'ยังไม่เปิดดู' }}
            </span>
            <b class="qt-row-total">฿{{ money(q.total) }}</b>
            <span :class="['tag', statusTag(q.status), 'qt-row-tag']">{{ statusLabel(q.status) }}</span>
          </button>
        </div>
      </section>
    </template>

    <!-- ========== Create ========== -->
    <template v-else-if="mode === 'create'">
      <PageHeader title="สร้างใบเสนอราคา">
        <template #secondary>
          <button type="button" class="btn" @click="leaveCreate">ยกเลิก</button>
        </template>
      </PageHeader>

      <div class="qt-editor">
        <div class="qt-editor-main">
          <!-- Step 1: customer -->
          <section class="card qt-panel">
            <h3 class="qt-step"><span>1</span>เลือกร้าน</h3>

            <div v-if="customerPicked" class="qt-picked">
              <div class="qt-picked-main">
                <b>{{ form.customer_name }}</b>
                <small
                  >{{ pickedCode || 'ร้านใหม่ ยังไม่มีรหัสลูกค้า'
                  }}<template v-if="pickedCode && form.customer_phone"> · {{ form.customer_phone }}</template></small
                >
              </div>
              <button type="button" class="btn" @click="clearCustomer">เปลี่ยนร้าน</button>
            </div>
            <label v-if="customerPicked && !pickedCode" class="qt-field">
              เบอร์โทรร้าน (ถ้ามี)
              <input
                id="qt-new-phone"
                v-model="form.customer_phone"
                class="input"
                type="tel"
                inputmode="tel"
                maxlength="40"
                autocomplete="off"
              />
            </label>

            <template v-if="!customerPicked">
              <div class="qt-search">
                <span class="qt-search-ico" aria-hidden="true">🔍</span>
                <input
                  id="qt-customer-search"
                  ref="customerInput"
                  v-model="customerSearch"
                  class="input qt-search-input"
                  type="text"
                  placeholder="พิมพ์ชื่อร้าน รหัสลูกค้า หรือเบอร์โทร"
                  autocomplete="off"
                  enterkeyhint="search"
                  @input="searchCustomers"
                />
                <span v-if="customerLoading" class="qt-spin" aria-label="กำลังค้นหา"></span>
              </div>
              <div v-if="customerSearch.trim()" class="qt-results">
                <button
                  v-for="c in customerResults"
                  :key="c.id"
                  type="button"
                  class="qt-result"
                  @click="pickCustomer(c)"
                >
                  <b>{{ c.customer_name }}</b>
                  <small
                    ><span class="qt-code">{{ c.erp_customer_code }}</span><template v-if="c.phone"> · {{ c.phone }}</template
                    ><template v-if="c.province"> · {{ c.province }}</template></small
                  >
                </button>
                <div v-if="!customerLoading && !customerResults.length" class="qt-hint">ไม่พบร้านนี้ในระบบ</div>
                <button type="button" class="qt-result qt-result-new" @click="useNewCustomer">
                  <b>+ ใช้ “{{ customerSearch.trim() }}” เป็นร้านใหม่</b>
                  <small>สำหรับร้านที่ยังไม่มีรหัสลูกค้า</small>
                </button>
              </div>
            </template>
          </section>

          <!-- Step 2: products -->
          <section class="card qt-panel">
            <h3 class="qt-step"><span>2</span>เลือกสินค้า</h3>
            <div class="qt-search">
              <span class="qt-search-ico" aria-hidden="true">🔍</span>
              <input
                id="qt-product-search"
                ref="productInput"
                v-model="productSearch"
                class="input qt-search-input"
                type="text"
                placeholder="พิมพ์ชื่อสินค้า รหัส หรือบาร์โค้ด"
                autocomplete="off"
                enterkeyhint="search"
                @input="searchProducts"
              />
              <button
                v-if="productSearch"
                type="button"
                class="qt-clear"
                aria-label="ล้างคำค้น"
                @click="clearProductSearch"
              >
                ✕
              </button>
              <span v-else-if="productLoading" class="qt-spin" aria-label="กำลังค้นหา"></span>
            </div>

            <div v-if="productSearch.trim()" class="qt-products">
              <article v-for="p in productResults" :key="p.erp_product_code" class="qt-prod">
                <img v-if="p.image_url" :src="p.image_url" alt="" class="qt-prod-img" loading="lazy" />
                <div v-else class="qt-prod-img qt-prod-noimg" aria-hidden="true">📦</div>
                <div class="qt-prod-body">
                  <b class="qt-prod-name">{{ p.product_name }}</b>
                  <span class="qt-code">{{ codeOf(p) }}</span>
                  <div class="qt-units">
                    <template v-for="u in unitsOf(p)" :key="u.unit + u.price">
                      <div v-if="cartLine(p, u)" class="qt-unit-in">
                        <span class="qt-unit-label">{{ u.unit }} · ฿{{ money(u.price) }}</span>
                        <QuotationQtyStepper
                          :qty="cartLine(p, u).qty"
                          :label="p.product_name"
                          small
                          @update:qty="(v) => (cartLine(p, u).qty = v)"
                          @remove="removeLine(cartLine(p, u))"
                        />
                      </div>
                      <button v-else type="button" class="qt-unit" @click="addProduct(p, u)">
                        <span>+ {{ u.unit }}</span>
                        <b>฿{{ money(u.price) }}</b>
                      </button>
                    </template>
                  </div>
                </div>
              </article>
              <div v-if="!productLoading && !productResults.length" class="qt-hint">ไม่พบสินค้า ลองพิมพ์คำอื่น</div>
            </div>
            <div v-else class="qt-hint">พิมพ์ชื่อสินค้า แล้วแตะหน่วยที่ต้องการ แตะซ้ำหรือกด + เพื่อเพิ่มจำนวน</div>
          </section>
        </div>

        <!-- Summary: side panel on PC, bottom sheet on phones -->
        <aside class="card qt-panel qt-summary qt-desktop-only" aria-label="สรุปใบเสนอราคา">
          <h3 class="qt-step"><span>3</span>ตรวจและบันทึก</h3>
          <QuotationSummary id-prefix="qt-side" />
        </aside>
      </div>

      <div class="qt-bar qt-mobile-only">
        <button type="button" class="qt-bar-cart" :disabled="!form.items.length" @click="cartOpen = true">
          <span class="qt-bar-badge">{{ form.items.length }}</span>
          <span class="qt-bar-total">
            <small>{{ form.items.length ? 'ดูรายการ / แก้ราคา' : 'ยังไม่มีสินค้า' }}</small>
            <b>฿{{ money(grandTotal) }}</b>
          </span>
        </button>
        <button type="button" class="btn primary qt-bar-save" :disabled="saving || !canSave" @click="save">
          {{ saving ? 'กำลังบันทึก…' : saveLabel }}
        </button>
      </div>

      <MobileBottomSheet :open="cartOpen" title="รายการในใบเสนอราคา" @close="cartOpen = false">
        <QuotationSummary id-prefix="qt-sheet" />
      </MobileBottomSheet>
    </template>

    <!-- ========== Detail ========== -->
    <template v-else-if="mode === 'detail'">
      <PageHeader :title="current ? current.customer_name : 'ใบเสนอราคา'" :subtitle="current ? current.quote_no : ''">
        <template #secondary>
          <button type="button" class="btn" @click="backToList">← รายการทั้งหมด</button>
        </template>
      </PageHeader>

      <SkeletonBlock v-if="detailLoading" variant="card" />
      <div v-else-if="current" class="qt-detail">
        <section class="card qt-panel qt-detail-actions">
          <div class="qt-detail-total">
            <span :class="['tag', statusTag(current.status)]">{{ statusLabel(current.status) }}</span>
            <small class="qt-muted">ยอดสุทธิ</small>
            <b>฿{{ money(current.total) }}</b>
            <small class="qt-muted">
              ยืนราคาถึง {{ thaiDate(current.valid_until) }} ·
              {{ current.view_count ? `ลูกค้าเปิดดูแล้ว ${current.view_count} ครั้ง` : 'ลูกค้ายังไม่เปิดดู' }}
            </small>
          </div>

          <template v-if="current.status === 'active'">
            <a class="btn qt-line-btn qt-big" :href="lineShareUrl(current)" target="_blank" rel="noopener"
              >ส่งให้ลูกค้าทาง LINE</a
            >
            <button
              v-if="current.can_send_line && !isExecutive"
              type="button"
              class="btn qt-big"
              :disabled="sending"
              @click="sendLine"
            >
              {{ sending ? 'กำลังส่ง…' : 'ส่งเข้าแชทร้านผ่าน POPSTAR' }}
            </button>
            <div class="qt-action-grid">
              <a class="btn" :href="current.share_url" target="_blank" rel="noopener">พิมพ์ A4</a>
              <a class="btn" :href="current.share_url + '?size=80'" target="_blank" rel="noopener">ใบเล็ก 80mm</a>
              <button type="button" class="btn" @click="copyLink">คัดลอกลิงก์</button>
              <button v-if="!isExecutive" type="button" class="btn" @click="duplicate">ทำซ้ำใบนี้</button>
            </div>
            <button v-if="!isExecutive" type="button" class="qt-text-danger" @click="revoke">
              ยกเลิกใบนี้ (ลูกค้าจะเปิดลิงก์ไม่ได้)
            </button>
          </template>
          <template v-else>
            <p class="qt-muted qt-closed-note">
              {{ current.status === 'expired' ? 'ใบนี้หมดอายุแล้ว ลูกค้าเปิดลิงก์ไม่ได้' : 'ใบนี้ถูกยกเลิกแล้ว ลูกค้าเปิดลิงก์ไม่ได้' }}
            </p>
            <button v-if="!isExecutive" type="button" class="btn primary qt-big" @click="duplicate">
              ทำใบใหม่จากใบนี้
            </button>
          </template>
        </section>

        <section class="card qt-panel qt-doc" aria-label="ตัวอย่างใบเสนอราคา">
          <header class="qt-doc-head">
            <div class="qt-doc-brand">
              <b>POPSTAR</b>
              <small>ใบเสนอราคาสินค้า</small>
            </div>
            <div class="qt-doc-title">
              <h3>ใบเสนอราคา</h3>
              <dl>
                <div><dt>เลขที่</dt><dd>{{ current.quote_no }}</dd></div>
                <div><dt>วันที่</dt><dd>{{ thaiDate(current.created_at) }}</dd></div>
                <div><dt>ยืนราคาถึง</dt><dd>{{ thaiDate(current.valid_until) }}</dd></div>
              </dl>
            </div>
          </header>
          <div class="qt-doc-to">
            <span class="qt-doc-label">เรียน</span>
            <b>{{ current.customer_name }}</b>
            <span v-if="current.erp_customer_code" class="qt-code">{{ current.erp_customer_code }}</span>
            <small v-if="current.customer_phone" class="qt-muted">โทร {{ current.customer_phone }}</small>
          </div>
          <div class="qt-doc-table-wrap">
            <table class="qt-doc-table">
              <thead>
                <tr>
                  <th class="c">ลำดับ</th>
                  <th>รหัส</th>
                  <th>รายการ</th>
                  <th class="r">จำนวน</th>
                  <th class="r">ราคา/หน่วย</th>
                  <th class="r">จำนวนเงิน</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="it in current.items || []" :key="it.line_no">
                  <td class="c qt-muted">{{ it.line_no }}</td>
                  <td><span v-if="it.erp_product_code" class="qt-code">{{ it.erp_product_code }}</span></td>
                  <td>
                    {{ it.product_name }}
                    <small v-if="Number(it.line_discount)" class="qt-doc-disc">ส่วนลด ฿{{ money(it.line_discount) }}</small>
                  </td>
                  <td class="r nowrap">{{ fmt(it.qty) }} {{ it.unit }}</td>
                  <td class="r">{{ money(it.unit_price) }}</td>
                  <td class="r strong">{{ money(it.amount) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <dl class="qt-sums">
            <div>
              <dt>รวมเป็นเงิน</dt>
              <dd>{{ money(current.subtotal) }}</dd>
            </div>
            <div v-if="Number(current.discount)">
              <dt>ส่วนลดท้ายบิล</dt>
              <dd>−{{ money(current.discount) }}</dd>
            </div>
            <div class="qt-sums-total">
              <dt>รวมทั้งสิ้น <small>(ราคานี้รวม VAT แล้ว)</small></dt>
              <dd>฿{{ money(current.total) }}</dd>
            </div>
          </dl>
          <p v-if="current.note" class="qt-note-view"><b>หมายเหตุ:</b> {{ current.note }}</p>
        </section>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, nextTick, provide, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useQuery } from '@tanstack/vue-query';
import PageHeader from '../../../shared/components/PageHeader.vue';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import MobileBottomSheet from '../../../shared/components/MobileBottomSheet.vue';
import QuotationQtyStepper from '../components/QuotationQtyStepper.vue';
import QuotationSummary from '../components/QuotationSummary.vue';
import { askConfirm, toast } from '../../../shared/composables/useUiStore.js';
import { crmGet, crmMutate, fmt, isExecutive, money } from '../composables/useCrmSession.js';

const route = useRoute();
const router = useRouter();

/* ---------- Mode lives in the URL so the phone's back button works ---------- */
const mode = computed(() => {
  if (route.query.new) return 'create';
  if (route.query.id) return 'detail';
  return 'list';
});
const go = (query) => router.push({ name: 'quotations', query });
const backToList = () => go({});

/* ---------- List ---------- */
const STATUS_TABS = [
  { id: 'all', label: 'ทั้งหมด' },
  { id: 'active', label: 'ใช้งาน' },
  { id: 'expired', label: 'หมดอายุ' },
  { id: 'revoked', label: 'ยกเลิก' },
];
const listFilter = ref('');
const statusFilter = ref('all');

const {
  data: list,
  isLoading: listLoading,
  refetch,
} = useQuery({
  queryKey: ['crm-quotations'],
  queryFn: ({ signal }) => crmGet('/quotations', { signal }),
});
const allQuotes = computed(() => list.value?.quotations || []);
const statusCount = (id) =>
  id === 'all' ? allQuotes.value.length : allQuotes.value.filter((q) => q.status === id).length;
const filteredQuotes = computed(() => {
  const term = listFilter.value.trim().toLowerCase();
  return allQuotes.value.filter(
    (q) =>
      (statusFilter.value === 'all' || q.status === statusFilter.value) &&
      (!term || `${q.customer_name} ${q.quote_no}`.toLowerCase().includes(term))
  );
});

/* ---------- Detail ---------- */
const current = ref(null);
const detailLoading = ref(false);
const sending = ref(false);

/** Shows what we already have at once, then refreshes view counts and status in the background. */
async function loadDetail(id) {
  const known = current.value?.id === id;
  if (!known) detailLoading.value = true;
  try {
    const fresh = await crmGet(`/quotations/${id}`);
    if (Number(route.query.id) === id) current.value = fresh;
  } catch (e) {
    if (!known) {
      toast.error('เปิดใบเสนอราคาไม่สำเร็จ', e);
      backToList();
    }
  } finally {
    detailLoading.value = false;
  }
}
watch(
  () => route.query.id,
  (id) => {
    if (id) loadDetail(Number(id));
  },
  { immediate: true }
);
const openQuote = (id) => go({ id });

/* ---------- Create ---------- */
const blankForm = () => ({
  erp_customer_id: null,
  customer_name: '',
  customer_phone: '',
  discount: 0,
  valid_days: 7,
  note: '',
  items: [],
});
const form = ref(blankForm());
const pickedCode = ref('');
const customerPicked = ref(false);
const customerInput = ref(null);
const productInput = ref(null);
const saving = ref(false);
const cartOpen = ref(false);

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
  productLoading
);
const searchProducts = () => runProductSearch(productSearch.value);
async function clearProductSearch() {
  productSearch.value = '';
  runProductSearch('');
  await nextTick();
  productInput.value?.focus();
}

const unitsOf = (p) => [p.small_unit, ...(p.extra_units || []), p.large_unit].filter((u) => u && u.unit);
const codeOf = (p) => p._code || p.erp_product_code;
const itemKey = (p, u) => `${codeOf(p)}|${u.unit}|${u.price}`;
const cartLine = (p, u) => form.value.items.find((it) => it.key === itemKey(p, u));

async function focusProducts() {
  await nextTick();
  productInput.value?.focus();
}

function pickCustomer(c) {
  form.value.erp_customer_id = c.id;
  form.value.customer_name = c.customer_name;
  form.value.customer_phone = c.phone || '';
  pickedCode.value = c.erp_customer_code;
  customerPicked.value = true;
  customerSearch.value = '';
  customerResults.value = [];
  if (!form.value.items.length) focusProducts();
}

function useNewCustomer() {
  form.value.erp_customer_id = null;
  form.value.customer_name = customerSearch.value.trim();
  form.value.customer_phone = '';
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
  form.value.items.push({
    key: itemKey(p, u),
    erp_product_code: codeOf(p),
    product_name: p.product_name,
    unit: u.unit,
    qty: 1,
    unit_price: Number(u.price),
    line_discount: 0,
    showPrice: false,
  });
}
function removeLine(line) {
  form.value.items = form.value.items.filter((it) => it !== line);
  if (!form.value.items.length) cartOpen.value = false;
}

const lineAmount = (it) =>
  Math.max(0, (Number(it.qty) || 0) * (Number(it.unit_price) || 0) - (Number(it.line_discount) || 0));
const subtotal = computed(() => form.value.items.reduce((s, it) => s + lineAmount(it), 0));
const grandTotal = computed(() => Math.max(0, subtotal.value - (Number(form.value.discount) || 0)));
const canSave = computed(
  () =>
    customerPicked.value &&
    form.value.customer_name.trim() &&
    form.value.items.length &&
    form.value.items.every((it) => Number(it.qty) > 0)
);
const saveLabel = computed(() => {
  if (!customerPicked.value) return 'เลือกร้านก่อน';
  if (!form.value.items.length) return 'เลือกสินค้าก่อน';
  return 'บันทึก';
});
const isDirty = computed(() => customerPicked.value || form.value.items.length > 0);

function resetForm(seed = null) {
  form.value = seed || blankForm();
  pickedCode.value = seed?._code || '';
  customerPicked.value = Boolean(seed);
  customerSearch.value = '';
  productSearch.value = '';
  customerResults.value = [];
  productResults.value = [];
  cartOpen.value = false;
}

function startNew() {
  resetForm();
  go({ new: 1 });
  nextTick(() => customerInput.value?.focus());
}

async function leaveCreate() {
  if (
    isDirty.value &&
    !(await askConfirm({ title: 'ทิ้งใบเสนอราคานี้?', message: 'สินค้าที่เลือกไว้จะหายไป', confirmLabel: 'ทิ้ง' }))
  )
    return;
  resetForm();
  backToList();
}

watch(mode, (m) => {
  if (m !== 'create') cartOpen.value = false;
});

function duplicate() {
  const q = current.value;
  resetForm({
    erp_customer_id: q.erp_customer_id ?? null,
    customer_name: q.customer_name,
    customer_phone: q.customer_phone || '',
    discount: Number(q.discount) || 0,
    valid_days: 7,
    note: q.note || '',
    items: (q.items || []).map((it, i) => ({
      key: `${it.erp_product_code || 'x'}|${it.unit}|${it.unit_price}|${i}`,
      erp_product_code: it.erp_product_code,
      product_name: it.product_name,
      unit: it.unit,
      qty: Number(it.qty),
      unit_price: Number(it.unit_price),
      line_discount: Number(it.line_discount) || 0,
      showPrice: false,
    })),
    _code: q.erp_customer_id ? q.erp_customer_code || 'ลูกค้าในระบบ' : '',
  });
  go({ new: 1 });
}

async function save() {
  saving.value = true;
  try {
    const { erp_customer_id, customer_name, customer_phone, discount, valid_days, note } = form.value;
    const payload = {
      erp_customer_id,
      customer_name,
      customer_phone: customer_phone || null,
      discount: Number(discount) || 0,
      valid_days: Number(valid_days) || 7,
      note: note || null,
      items: form.value.items.map(({ erp_product_code, product_name, unit, qty, unit_price, line_discount }) => ({
        erp_product_code,
        product_name,
        unit,
        qty,
        unit_price,
        line_discount: line_discount || 0,
      })),
    };
    const saved = await crmMutate('/quotations', 'POST', payload);
    current.value = saved;
    resetForm();
    refetch();
    toast.success('บันทึกแล้ว ส่งให้ลูกค้าได้เลย');
    router.replace({ name: 'quotations', query: { id: saved.id } });
  } catch (e) {
    toast.error('บันทึกไม่สำเร็จ', e);
  } finally {
    saving.value = false;
  }
}

/* ---------- Detail actions ---------- */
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
  if (!(await askConfirm({ title: 'ยกเลิกใบเสนอราคานี้?', message: 'ลูกค้าจะเปิดลิงก์ใบนี้ไม่ได้อีก', confirmLabel: 'ยกเลิกใบนี้' }))) {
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
const thaiDate = (d) =>
  d ? new Date(d).toLocaleDateString('th-TH', { day: 'numeric', month: 'short', year: '2-digit' }) : '';

/* Shared with QuotationSummary (side panel on PC, bottom sheet on phones). */
provide('quotationDraft', { form, lineAmount, subtotal, grandTotal, canSave, saving, saveLabel, save, removeLine });
</script>

<style scoped>
.qt {
  display: grid;
  gap: 14px;
}
.qt-panel {
  padding: 16px;
  display: grid;
  gap: 12px;
  align-content: start;
}
.qt-muted {
  color: var(--muted);
  font-size: 12.5px;
}
.qt-hint {
  color: var(--muted);
  font-size: 13.5px;
  text-align: center;
  padding: 12px 8px;
}

/* Shared search box */
.qt-search {
  position: relative;
}
.qt-search-ico {
  position: absolute;
  left: 13px;
  top: 50%;
  transform: translateY(-50%);
  font-size: 15px;
  opacity: 0.55;
  pointer-events: none;
}
.qt-search-input {
  width: 100%;
  padding-left: 40px !important;
  padding-right: 40px !important;
  font-size: 16px;
  min-height: 48px;
}
.qt-spin {
  position: absolute;
  right: 14px;
  top: 50%;
  width: 18px;
  height: 18px;
  margin-top: -9px;
  border: 2px solid var(--border);
  border-top-color: var(--blue);
  border-radius: 50%;
  animation: qtspin 0.7s linear infinite;
}
.qt-clear {
  position: absolute;
  right: 4px;
  top: 50%;
  transform: translateY(-50%);
  width: 40px;
  height: 40px;
  border: 0;
  background: none;
  color: var(--muted);
  font-size: 15px;
  cursor: pointer;
}
@keyframes qtspin {
  to {
    transform: rotate(360deg);
  }
}

/* ---------- List ---------- */
.qt-list-tools {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
}
.qt-list-tools .qt-search {
  flex: 1 1 280px;
}
.qt-count {
  font-weight: 500;
  opacity: 0.65;
  margin-left: 2px;
}
.qt-empty {
  display: grid;
  justify-items: center;
  gap: 8px;
  text-align: center;
  padding: 28px 12px;
  color: var(--muted);
}
.qt-empty b {
  color: var(--ink);
  font-size: 16px;
}
.qt-empty-ico {
  font-size: 36px;
}
.qt-rows {
  display: grid;
}
.qt-rows-head {
  display: none;
}
.qt-row {
  display: grid;
  grid-template-columns: 1fr auto;
  grid-template-areas: 'name total' 'meta tag' 'views tag';
  gap: 2px 12px;
  align-items: center;
  width: 100%;
  min-height: 64px;
  padding: 12px 4px;
  text-align: left;
  background: none;
  border: 0;
  border-top: 1px solid var(--border);
  font: inherit;
  color: inherit;
  cursor: pointer;
}
.qt-row:hover,
.qt-row:focus-visible {
  background: var(--blue-soft);
}
.qt-row-name {
  grid-area: name;
  font-size: 15px;
  min-width: 0;
  overflow-wrap: anywhere;
}
.qt-row-meta {
  grid-area: meta;
  color: var(--muted);
  font-size: 12.5px;
}
.qt-row-views {
  grid-area: views;
  color: var(--muted);
  font-size: 12.5px;
}
.qt-row-views.seen {
  color: var(--green);
}
.qt-row-total {
  grid-area: total;
  font-size: 15px;
  text-align: right;
  white-space: nowrap;
}
.qt-row-tag {
  grid-area: tag;
  justify-self: end;
}

/* ---------- Create ---------- */
.qt-editor {
  display: grid;
  gap: 14px;
}
.qt-editor-main {
  display: grid;
  gap: 14px;
  align-content: start;
  min-width: 0;
}
.qt-step {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0;
  font-size: 16px;
}
.qt-step span {
  display: inline-grid;
  place-items: center;
  width: 26px;
  height: 26px;
  border-radius: 50%;
  background: var(--blue);
  color: #fff;
  font-size: 13px;
  flex: none;
}
.qt-section-title {
  margin: 0;
  font-size: 16px;
}
.qt-results {
  display: grid;
  border: 1px solid var(--border);
  border-radius: 12px;
  overflow: hidden;
}
.qt-result {
  display: grid;
  gap: 2px;
  text-align: left;
  padding: 12px 14px;
  background: none;
  border: 0;
  border-bottom: 1px solid var(--border);
  font: inherit;
  color: inherit;
  cursor: pointer;
  min-height: 56px;
}
.qt-result:hover,
.qt-result:focus-visible {
  background: var(--blue-soft);
}
.qt-result small {
  color: var(--muted);
  font-size: 12.5px;
}
.qt-result-new {
  background: #f8fafc;
  border-bottom: 0;
}
.qt-result-new b {
  color: var(--blue);
}
.qt-picked {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  background: var(--blue-soft);
  border: 1px solid #bfdbfe;
  border-radius: 12px;
  padding: 12px 14px;
}
.qt-picked-main {
  display: grid;
  gap: 2px;
  min-width: 0;
}
.qt-picked-main b {
  font-size: 15.5px;
  overflow-wrap: anywhere;
}
.qt-picked-main small {
  color: var(--muted);
  font-size: 12.5px;
}
.qt-field {
  display: grid;
  gap: 4px;
  font-size: 12.5px;
  color: var(--muted);
}
.qt-field .input {
  font-size: 16px;
  min-height: 44px;
}

.qt-products {
  display: grid;
  gap: 8px;
}
.qt-prod {
  display: flex;
  gap: 12px;
  border: 1px solid var(--border);
  border-radius: 12px;
  padding: 10px;
}
.qt-prod-img {
  width: 60px;
  height: 60px;
  flex: none;
  border-radius: 10px;
  object-fit: cover;
  background: #f1f5f9;
}
.qt-prod-noimg {
  display: grid;
  place-items: center;
  font-size: 24px;
}
.qt-prod-body {
  display: grid;
  gap: 4px;
  min-width: 0;
  flex: 1;
}
.qt-prod-name {
  font-size: 14.5px;
  line-height: 1.35;
  overflow-wrap: anywhere;
}
.qt-units {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 4px;
}
.qt-unit {
  display: inline-flex;
  gap: 8px;
  align-items: baseline;
  border: 1.5px solid var(--blue);
  color: var(--blue);
  background: #fff;
  border-radius: 999px;
  padding: 8px 14px;
  font: inherit;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  min-height: 44px;
}
.qt-unit:hover {
  background: var(--blue-soft);
}
.qt-unit-in {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  background: var(--blue-soft);
  border: 1.5px solid var(--blue);
  border-radius: 12px;
  padding: 4px 4px 4px 12px;
}
.qt-unit-label {
  font-size: 13.5px;
  font-weight: 600;
  color: var(--blue);
}

/* Phone bottom bar: sits above the app's bottom menu */
.qt-bar {
  position: fixed;
  left: 0;
  right: 0;
  bottom: calc(var(--bottom-nav-h) + env(safe-area-inset-bottom, 0px));
  z-index: 39;
  display: flex;
  gap: 10px;
  align-items: center;
  padding: 10px 14px;
  background: var(--surface);
  border-top: 1px solid var(--border);
  box-shadow: 0 -6px 18px rgba(15, 23, 42, 0.08);
}
.qt-bar-cart {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 10px;
  background: none;
  border: 0;
  padding: 4px 0;
  font: inherit;
  color: inherit;
  text-align: left;
  cursor: pointer;
}
.qt-bar-cart:disabled {
  cursor: default;
}
.qt-bar-badge {
  display: inline-grid;
  place-items: center;
  min-width: 34px;
  height: 34px;
  padding: 0 8px;
  border-radius: 999px;
  background: var(--blue-soft);
  color: var(--blue);
  font-weight: 800;
}
.qt-bar-total {
  display: grid;
  min-width: 0;
}
.qt-bar-total small {
  color: var(--blue);
  font-size: 12.5px;
  font-weight: 600;
}
.qt-bar-cart:disabled .qt-bar-total small {
  color: var(--muted);
}
.qt-bar-total b {
  font-size: 20px;
  line-height: 1.2;
}
.qt-bar-save {
  min-height: 50px;
  padding: 10px 22px;
  font-size: 16px;
  flex: none;
}

/* ---------- Detail ---------- */
.qt-detail {
  display: grid;
  gap: 14px;
}
.qt-detail-total {
  display: grid;
  justify-items: start;
  gap: 4px;
}
.qt-detail-total b {
  font-size: 30px;
  line-height: 1.15;
}
.qt-line-btn {
  background: #06c755 !important;
  color: #fff !important;
  border-color: #06c755 !important;
  text-decoration: none;
}
.qt-action-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}
.qt-action-grid .btn {
  min-height: 46px;
  text-decoration: none;
}
.qt-detail-actions a.btn {
  text-decoration: none;
}
.qt-text-danger {
  justify-self: center;
  border: 0;
  background: none;
  color: var(--red);
  font: inherit;
  font-size: 13.5px;
  cursor: pointer;
  padding: 10px;
  min-height: 44px;
}
.qt-closed-note {
  margin: 0;
}
.qt-items {
  display: grid;
}
.qt-item {
  display: flex;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 0;
  border-bottom: 1px solid var(--border);
}
.qt-item-name {
  display: grid;
  gap: 2px;
  min-width: 0;
}
.qt-item-name b {
  font-size: 14.5px;
  overflow-wrap: anywhere;
}
.qt-item-amt {
  white-space: nowrap;
}
.qt-note-view {
  margin: 0;
  font-size: 14px;
}

/* ---------- Phones / tablets ---------- */
.qt-desktop-only {
  display: none;
}
@media (max-width: 1024px) {
  .qt-new-btn {
    width: 100%;
    min-height: 48px;
    font-size: 16px;
  }
  .qt-status-tabs {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(4, 1fr);
  }
  /* Leave room for the fixed bar above the bottom menu */
  .qt-editor {
    padding-bottom: 84px;
  }
}

/* ---------- PC ---------- */
@media (min-width: 1025px) {
  .qt-mobile-only {
    display: none !important;
  }
  .qt-desktop-only {
    display: grid;
  }
  .qt-editor {
    grid-template-columns: minmax(0, 1fr) 400px;
    align-items: start;
  }
  .qt-summary {
    position: sticky;
    top: 84px;
    max-height: calc(100vh - 100px);
    overflow-y: auto;
  }
  .qt-products {
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
  }
  .qt-rows-head {
    display: grid;
    grid-template-columns: minmax(0, 2fr) minmax(0, 1.3fr) minmax(0, 1.2fr) 130px 100px;
    gap: 12px;
    padding: 6px 8px;
    color: var(--muted);
    font-size: 12.5px;
    font-weight: 600;
  }
  .qt-rows-head .r {
    text-align: right;
  }
  .qt-row {
    grid-template-columns: minmax(0, 2fr) minmax(0, 1.3fr) minmax(0, 1.2fr) 130px 100px;
    grid-template-areas: 'name meta views total tag';
    padding: 12px 8px;
    min-height: 56px;
  }
  .qt-row-tag {
    justify-self: start;
  }
  .qt-detail {
    grid-template-columns: 360px minmax(0, 1fr);
    align-items: start;
  }
  .qt-detail-actions {
    position: sticky;
    top: 84px;
  }
}
.qt-big {
  width: 100%;
  min-height: 50px;
  font-size: 16px;
}
.qt-sums {
  display: grid;
  gap: 4px;
  margin: 0;
  padding-top: 10px;
  border-top: 1px dashed var(--border);
}
.qt-sums > div {
  display: flex;
  justify-content: space-between;
  gap: 10px;
  font-size: 14px;
}
.qt-sums dt {
  color: var(--muted);
}
.qt-sums dd {
  margin: 0;
  font-weight: 600;
}
.qt-sums .qt-sums-total dt {
  color: var(--ink);
  font-weight: 700;
  font-size: 15px;
}
.qt-sums .qt-sums-total dd {
  font-size: 22px;
  font-weight: 800;
}

/* ===== JET ERP look (same tokens as ERPPOP's erp-layout.css), scoped to this page ===== */
.qt {
  --jet-primary: #1585c0;
  --jet-primary-soft: #eef4f9;
  --jet-primary-ink: #147db5;
  --jet-green: #168a65;
  --jet-green-soft: #eaf7f1;
  --jet-ink: #1d3b52;
  --jet-muted: #627481;
  --jet-border: #dbe7ef;
  --jet-soft: #f7fbfe;
  --jet-shadow: 0 12px 34px rgba(29, 59, 82, 0.08);
  font-family: 'IBM Plex Sans Thai', 'Noto Sans Thai', 'Leelawadee UI', Tahoma, sans-serif;
  color: var(--jet-ink);
}
.qt :deep(.card),
.qt .card {
  border: 1px solid var(--jet-border);
  border-radius: 12px;
  box-shadow: var(--jet-shadow);
}
.qt :deep(.btn.primary),
.qt .btn.primary {
  background: linear-gradient(135deg, #1a9bdc, #20a67a);
  border-color: transparent;
  color: #fff;
}
.qt :deep(.input),
.qt .input {
  border-color: var(--jet-border);
  border-radius: 9px;
}
.qt :deep(.input:focus),
.qt .input:focus {
  border-color: var(--jet-primary);
  box-shadow: 0 0 0 3px rgba(21, 133, 192, 0.14);
}
.qt-muted,
.qt-hint {
  color: var(--jet-muted);
}
.qt-step span {
  background: var(--jet-primary);
}
.qt-code {
  display: inline-block;
  font-family: ui-monospace, 'SFMono-Regular', Consolas, monospace;
  font-size: 11.5px;
  font-weight: 600;
  color: var(--jet-primary-ink);
  background: var(--jet-primary-soft);
  border: 1px solid #d6e6f2;
  border-radius: 6px;
  padding: 1px 6px;
  line-height: 1.5;
  vertical-align: middle;
}
.qt-docno {
  color: var(--jet-primary);
  font-weight: 700;
}
.qt-rows-head {
  background: var(--jet-soft);
  color: var(--jet-muted);
  border-bottom: 1px solid var(--jet-border);
}
.qt-row {
  border-bottom: 1px solid var(--jet-border);
}
.qt-row:hover {
  background: var(--jet-soft);
}
.qt-row-total {
  color: var(--jet-ink);
}
.qt-unit {
  border-color: var(--jet-primary);
  color: var(--jet-primary);
}
.qt-unit:hover {
  background: var(--jet-primary-soft);
}
.qt-picked {
  background: var(--jet-primary-soft);
  border-color: #c9deee;
}
.qt-result-new b {
  color: var(--jet-primary);
}

/* Document preview, laid out like JET ERP's printed quotation */
.qt-doc {
  gap: 0;
  padding: 22px 24px;
}
.qt-doc-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 16px;
  flex-wrap: wrap;
  padding-bottom: 14px;
  border-bottom: 2px solid var(--jet-ink);
}
.qt-doc-brand {
  display: grid;
  gap: 2px;
}
.qt-doc-brand b {
  font-size: 20px;
  letter-spacing: 0.04em;
  color: var(--jet-primary);
}
.qt-doc-brand small {
  color: var(--jet-muted);
}
.qt-doc-title {
  text-align: right;
}
.qt-doc-title h3 {
  margin: 0 0 4px;
  font-size: 20px;
  font-weight: 700;
}
.qt-doc-title dl {
  margin: 0;
  display: grid;
  gap: 1px;
  font-size: 13px;
}
.qt-doc-title dl div {
  display: flex;
  justify-content: flex-end;
  gap: 6px;
}
.qt-doc-title dt {
  color: var(--jet-muted);
}
.qt-doc-title dd {
  margin: 0;
  font-weight: 600;
}
.qt-doc-to {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding: 12px 0;
  border-bottom: 1px solid var(--jet-border);
}
.qt-doc-label {
  font-weight: 700;
}
.qt-doc-table-wrap {
  overflow-x: auto;
  margin: 10px 0 4px;
}
.qt-doc-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13.5px;
  min-width: 560px;
}
.qt-doc-table th {
  background: var(--jet-soft);
  color: var(--jet-muted);
  font-weight: 600;
  text-align: left;
  padding: 9px 10px;
  border-bottom: 1px solid var(--jet-border);
  white-space: nowrap;
}
.qt-doc-table td {
  padding: 9px 10px;
  border-bottom: 1px solid var(--jet-border);
  vertical-align: top;
}
.qt-doc-table .r {
  text-align: right;
  font-variant-numeric: tabular-nums;
}
.qt-doc-table .c {
  text-align: center;
}
.qt-doc-table .nowrap {
  white-space: nowrap;
}
.qt-doc-table .strong {
  font-weight: 700;
}
.qt-doc-disc {
  display: block;
  color: var(--jet-green);
  font-size: 12px;
}
.qt-doc .qt-sums {
  margin-left: auto;
  width: min(100%, 340px);
  padding-top: 8px;
}
.qt-doc .qt-sums-total dd {
  color: var(--jet-green);
}
.qt-doc .qt-sums-total small {
  color: var(--jet-muted);
  font-weight: 400;
  font-size: 11.5px;
}
.qt-doc .qt-note-view {
  margin-top: 12px;
}
@media (max-width: 600px) {
  .qt-doc {
    padding: 16px;
  }
  .qt-doc-title {
    text-align: left;
  }
  .qt-doc-title dl div {
    justify-content: flex-start;
  }
}
</style>

<style>
@import url('https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@400;500;600;700&display=swap');
</style>
