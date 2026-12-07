<template>
  <div>
    <FullScreenMobileForm
      :open="open"
      :title="sheetTitle"
      :step-label="`${validItemsCount} รายการ · ฿${money(grandTotal)}`"
      :dirty="isDirty && !pickerOpen"
      @close="handleBuilderClose"
    >
      <div class="qbs-body">
        <!-- ================= Customer & Validity Section ================= -->
        <section class="qbs-section">
          <!-- Compact 1-Line Summary Bar (when collapsed & customer chosen) -->
          <div
            v-if="!customerExpanded && hasCustomer"
            class="qbs-cust-summary"
            role="button"
            tabindex="0"
            @click="customerExpanded = true"
            @keydown.enter.prevent="customerExpanded = true"
          >
            <div class="qbs-cust-summary-main">
              <div class="qbs-cust-summary-top">
                <span :class="['qbs-cust-badge', form.erp_customer_id ? 'erp' : 'walkin']">
                  {{ pickedCode || 'ลูกค้าใหม่' }}
                </span>
                <strong class="qbs-cust-summary-name">{{ activeCustomerName }}</strong>
              </div>
              <div class="qbs-cust-summary-meta">
                <span v-if="form.customer_phone">{{ form.customer_phone }} · </span>
                <span>ยืนราคา {{ activeValidDays }} วัน (ถึง {{ thaiDateShort(form.valid_until) }})</span>
              </div>
            </div>
            <button type="button" class="btn light qbs-edit-cust-btn" @click.stop="customerExpanded = true">
              เปลี่ยน / แก้ไข
            </button>
          </div>

          <!-- Expanded Customer & Validity Card -->
          <div v-else class="qbs-card qbs-cust-card">
            <div class="qbs-card-head">
              <strong>ข้อมูลลูกค้า &amp; วันยืนราคา</strong>
              <button
                v-if="hasCustomer"
                type="button"
                class="btn light qbs-collapse-btn"
                @click="customerExpanded = false"
              >
                ✓ พับส่วนลูกค้า
              </button>
            </div>

            <!-- Selected ERP Customer Pill OR Lookup -->
            <div v-if="form.erp_customer_id" class="qbs-picked-box">
              <div class="qbs-picked-meta">
                <span class="qbs-cust-badge erp">{{ pickedCode || 'ERP' }}</span>
                <div>
                  <strong class="qbs-picked-name">{{ form.customer_name }}</strong>
                  <small v-if="pickedProvince" class="muted"> · {{ pickedProvince }}</small>
                </div>
              </div>
              <button type="button" class="btn qbs-clear-cust-btn" @click="clearCustomer">เปลี่ยนลูกค้า</button>
            </div>

            <template v-else>
              <!-- Customer Lookup Search (picker=1 fast path) -->
              <div class="qbs-field">
                <label for="qbs-cust-search">ค้นหาลูกค้าจากทะเบียน Bplus หรือพิมพ์ชื่อลูกค้าใหม่</label>
                <div class="app-search-pill qbs-search-pill">
                  <span class="app-search-ico" aria-hidden="true">🔍</span>
                  <input
                    id="qbs-cust-search"
                    v-model="customerSearch"
                    type="search"
                    class="qbs-input"
                    placeholder="พิมพ์ชื่อร้าน รหัสลูกค้า หรือเบอร์โทร"
                    autocomplete="off"
                    @focus="onCustomerFocus"
                  />
                  <button
                    v-if="customerSearch"
                    type="button"
                    class="qbs-clear-ico"
                    aria-label="ล้างคำค้นหาลูกค้า"
                    @click="clearCustomerSearch"
                  >
                    <span>✕</span>
                  </button>
                </div>
              </div>

              <!-- Search Results + Walk-in Fallback -->
              <div v-if="customerResultsOpen" class="qbs-cust-results">
                <button v-if="customerSearch.trim()" type="button" class="qbs-walkin-opt" @click="useWalkInFromSearch">
                  <span class="qbs-walkin-plus">＋</span>
                  <span
                    >ใช้ชื่อ <b>"{{ customerSearch.trim() }}"</b> เป็นลูกค้าใหม่</span
                  >
                </button>

                <div v-if="customerLoading" class="qbs-cust-hint">กำลังค้นหาลูกค้า…</div>
                <template v-else-if="customerResults.length || leadResults.length">
                  <button
                    v-for="c in customerResults"
                    :key="`erp-${c.id}`"
                    type="button"
                    class="qbs-cust-opt"
                    @click="pickCustomer(c)"
                  >
                    <div class="qbs-cust-opt-top">
                      <span class="qbs-cust-badge erp">{{ c.erp_customer_code }}</span>
                      <strong>{{ c.customer_name }}</strong>
                    </div>
                    <small v-if="c.phone || c.province || c.address" class="muted">
                      {{ [c.phone, c.province, c.address].filter(Boolean).join(' · ') }}
                    </small>
                  </button>
                  <button
                    v-for="l in leadResults"
                    :key="`lead-${l.id}`"
                    type="button"
                    class="qbs-cust-opt"
                    @click="pickLeadCustomer(l)"
                  >
                    <div class="qbs-cust-opt-top">
                      <span class="qbs-cust-badge walkin">Lead</span>
                      <strong>{{ l.customer_name }}</strong>
                    </div>
                    <small v-if="l.phone || l.province || l.address" class="muted">
                      {{ [l.phone, l.province, l.address].filter(Boolean).join(' · ') }}
                    </small>
                  </button>
                </template>
                <div v-else-if="customerSearch.trim()" class="qbs-cust-hint">
                  ไม่พบในทะเบียนลูกค้า ERP — แตะปุ่มด้านบนเพื่อใช้เป็นลูกค้าใหม่ได้ทันที
                </div>
              </div>

              <!-- Walk-in Name Field (shown when walk-in is active or manually editing) -->
              <div v-if="form.walk_in_name || showManualWalkIn" class="qbs-field">
                <label for="qbs-walkin-name">ชื่อลูกค้า (ยังไม่ลงทะเบียน Bplus)</label>
                <input
                  id="qbs-walkin-name"
                  v-model="form.walk_in_name"
                  type="text"
                  class="input qbs-input"
                  maxlength="255"
                  placeholder="เช่น ร้านหมูกระทะคุณเอ"
                />
              </div>
              <div v-else class="qbs-walkin-trigger-row">
                <button type="button" class="btn light qbs-mini-pill" @click="showManualWalkIn = true">
                  ＋ กรอกชื่อลูกค้าใหม่เอง
                </button>
              </div>
            </template>

            <!-- Phone & Collapsible Address -->
            <div class="qbs-cust-grid">
              <div class="qbs-field">
                <label for="qbs-phone">เบอร์โทรลูกค้า (ถ้ามี)</label>
                <input
                  id="qbs-phone"
                  v-model="form.customer_phone"
                  type="tel"
                  inputmode="tel"
                  class="input qbs-input"
                  maxlength="40"
                  placeholder="08x-xxx-xxxx"
                />
              </div>

              <div class="qbs-field">
                <label>ยืนราคาถึงวันที่</label>
                <NiceDateInput
                  v-model="form.valid_until"
                  :min="dateAfter(1)"
                  :max="dateAfter(90)"
                  :clearable="false"
                  placeholder="เลือกวันหมดอายุ"
                />
              </div>
            </div>

            <!-- 1-tap Validity Chips -->
            <div class="qbs-validity-chips" role="group" aria-label="จำนวนวันยืนราคา">
              <button
                v-for="d in VALIDITY_OPTIONS"
                :key="d"
                type="button"
                :class="['qbs-chip-btn', { active: activeValidDays === d }]"
                @click="setValidDays(d)"
              >
                {{ d }} วัน
              </button>
            </div>

            <!-- Collapsible Address -->
            <div v-if="addressExpanded || form.customer_address" class="qbs-field">
              <div class="qbs-label-row">
                <label for="qbs-address">ที่อยู่ลูกค้า (แสดงในหัวใบเสนอราคา)</label>
                <button
                  v-if="!form.customer_address"
                  type="button"
                  class="qbs-text-link"
                  @click="addressExpanded = false"
                >
                  ซ่อน
                </button>
              </div>
              <textarea
                id="qbs-address"
                v-model="form.customer_address"
                rows="2"
                class="input qbs-input qbs-textarea"
                maxlength="500"
                placeholder="บ้านเลขที่ ถนน ตำบล อำเภอ จังหวัด"
              ></textarea>
            </div>
            <div v-else>
              <button type="button" class="btn light qbs-mini-pill" @click="addressExpanded = true">
                📍 ＋ เพิ่มที่อยู่ลูกค้า
              </button>
            </div>
          </div>
        </section>

        <!-- ================= Line Items Section ================= -->
        <section class="qbs-section">
          <div class="qbs-items-header">
            <h4>รายการสินค้า ({{ form.items.length }})</h4>
            <div class="qbs-items-actions">
              <button type="button" class="btn light qbs-add-manual-btn" @click="addManualRow">＋ พิมพ์เอง</button>
              <button type="button" class="btn primary qbs-add-catalog-btn" @click="openBatchPicker">
                🛍️ เลือกสินค้า
              </button>
            </div>
          </div>

          <div v-if="!form.items.length" class="qbs-empty-items">
            <p class="qbs-empty-title">ยังไม่มีสินค้าในใบเสนอราคา</p>
            <p class="small muted">เปิดแค็ตตาล็อกเพื่อเลือกสินค้าหลายรายการพร้อมรูปภาพและราคาตามหน่วย</p>
            <button type="button" class="btn primary qbs-open-cat-hero" @click="openBatchPicker">
              🔍 เลือกสินค้าจากแค็ตตาล็อก
            </button>
          </div>

          <div v-else class="qbs-items-list">
            <article v-for="(row, idx) in form.items" :key="row.key" class="qbs-item-card">
              <!-- Top: 48x48 photo + wrapped title + SKU chip + Swap/Delete -->
              <div class="qbs-item-top">
                <div class="qbs-item-thumb-wrap">
                  <img
                    v-if="hasRowRealImage(row)"
                    :src="row.image_url"
                    :alt="row.product_name || 'สินค้า'"
                    class="qbs-item-thumb"
                    width="48"
                    height="48"
                    loading="lazy"
                    decoding="async"
                    @error="markImageFailed(row.image_url)"
                  />
                  <template v-else-if="hasRowFallbackImage(row)">
                    <img
                      :src="row.fallback_image_url"
                      :alt="row.product_name || 'สินค้า'"
                      class="qbs-item-thumb is-fallback"
                      width="48"
                      height="48"
                      loading="lazy"
                      decoding="async"
                      @error="markImageFailed(row.fallback_image_url)"
                    />
                    <span v-if="!row.has_real_image && row.fallback_image_url" class="qbs-item-fb-dot">หมวดหมู่</span>
                  </template>
                  <div v-else class="qbs-item-thumb qbs-item-thumb-empty" aria-hidden="true">📦</div>
                </div>

                <div class="qbs-item-title-col">
                  <template v-if="row.is_manual">
                    <input
                      v-model="row.product_name"
                      type="text"
                      class="input qbs-input qbs-manual-name"
                      maxlength="255"
                      placeholder="พิมพ์ชื่อสินค้า / รายละเอียด"
                    />
                  </template>
                  <template v-else>
                    <strong class="qbs-item-name">{{ row.product_name }}</strong>
                    <div class="qbs-item-tags">
                      <span v-if="row.erp_product_code" class="qbs-sku">{{ row.erp_product_code }}</span>
                      <span v-else class="qbs-manual-badge">รายการอิสระ</span>
                      <span v-if="!row.unit_options?.length && row.unit" class="qbs-unit-tag">{{ row.unit }}</span>
                    </div>
                  </template>
                </div>

                <div class="qbs-item-top-btns">
                  <button
                    type="button"
                    class="btn light qbs-swap-btn"
                    :aria-label="`เปลี่ยนสินค้าแถวที่ ${idx + 1}`"
                    @click="openSwapPicker(idx)"
                  >
                    เปลี่ยน
                  </button>
                  <button
                    type="button"
                    class="qbs-del-btn"
                    :aria-label="`ลบรายการที่ ${idx + 1}`"
                    @click="removeRow(idx)"
                  >
                    ✕
                  </button>
                </div>
              </div>

              <!-- Inline Unit Switcher Pills (when catalog unit options exist) -->
              <div v-if="row.unit_options?.length" class="qbs-unit-pills" role="group" aria-label="เลือกหน่วยสินค้า">
                <button
                  v-for="u in row.unit_options"
                  :key="`${row.key}-${u.unit}-${u.price}`"
                  type="button"
                  :class="['qbs-unit-pill', { active: row.unit === u.unit }]"
                  @click="switchRowUnit(row, u)"
                >
                  <span>{{ u.unit }}</span>
                  <span v-if="Number(u.unit_qty) > 1" class="qbs-unit-qty">×{{ fmtQty(u.unit_qty) }}</span>
                  <b>฿{{ money(u.price) }}</b>
                </button>
              </div>
              <div v-else-if="row.is_manual" class="qbs-field">
                <label :for="`qbs-unit-${row.key}`">หน่วยนับ</label>
                <input
                  :id="`qbs-unit-${row.key}`"
                  v-model="row.unit"
                  type="text"
                  class="input qbs-input"
                  maxlength="60"
                  placeholder="เช่น ชิ้น / แพ็ค / ลัง"
                />
              </div>

              <!-- Thumb-Friendly Stepper + Price + Line Total -->
              <div class="qbs-item-controls">
                <div class="qbs-ctrl-qty">
                  <span class="qbs-ctrl-label">จำนวน</span>
                  <div class="qbs-stepper">
                    <button
                      type="button"
                      class="qbs-step-btn"
                      :disabled="Number(row.qty) <= 1"
                      aria-label="ลดจำนวน 1"
                      @click="stepQty(row, -1)"
                    >
                      −
                    </button>
                    <input
                      :id="`qbs-qty-${row.key}`"
                      v-model.number="row.qty"
                      type="number"
                      min="0.001"
                      step="any"
                      inputmode="decimal"
                      class="input qbs-input qbs-qty-input"
                      aria-label="จำนวน"
                      @focus="$event.target.select()"
                    />
                    <button type="button" class="qbs-step-btn" aria-label="เพิ่มจำนวน 1" @click="stepQty(row, 1)">
                      +
                    </button>
                  </div>
                </div>

                <div class="qbs-ctrl-price">
                  <label :for="`qbs-price-${row.key}`" class="qbs-ctrl-label">ราคา/หน่วย</label>
                  <input
                    :id="`qbs-price-${row.key}`"
                    v-model.number="row.unit_price"
                    type="number"
                    min="0"
                    step="0.01"
                    inputmode="decimal"
                    class="input qbs-input qbs-price-input"
                    @focus="$event.target.select()"
                  />
                </div>
              </div>

              <!-- Optional Line Discount + Live Line Subtotal -->
              <div class="qbs-item-foot">
                <div class="qbs-line-disc-slot">
                  <div v-if="row.show_discount || Number(row.line_discount) > 0" class="qbs-line-disc-input-wrap">
                    <label :for="`qbs-disc-${row.key}`" class="qbs-ctrl-label">ส่วนลดรายการ (฿)</label>
                    <input
                      :id="`qbs-disc-${row.key}`"
                      v-model.number="row.line_discount"
                      type="number"
                      min="0"
                      step="0.01"
                      inputmode="decimal"
                      class="input qbs-input qbs-disc-input"
                      @focus="$event.target.select()"
                    />
                  </div>
                  <button v-else type="button" class="btn light qbs-mini-disc-btn" @click="row.show_discount = true">
                    ＋ ส่วนลดรายการ
                  </button>
                </div>

                <div class="qbs-line-subtotal">
                  <span class="qbs-ctrl-label">รวมรายการ</span>
                  <strong>฿{{ money(lineAmount(row)) }}</strong>
                </div>
              </div>
            </article>
          </div>
        </section>

        <!-- ================= Discount, Note & VAT Breakdown ================= -->
        <section class="qbs-section">
          <div class="qbs-card qbs-totals-card">
            <div class="qbs-extra-toggles">
              <button
                type="button"
                :class="['btn light qbs-toggle-pill', { active: showBillDiscount || Number(form.discount) > 0 }]"
                @click="showBillDiscount = !showBillDiscount"
              >
                🏷️ ส่วนลดท้ายบิล
              </button>
              <button
                type="button"
                :class="['btn light qbs-toggle-pill', { active: showNote || Boolean(form.note.trim()) }]"
                @click="showNote = !showNote"
              >
                📝 หมายเหตุ / เงื่อนไข
              </button>
            </div>

            <div v-if="showBillDiscount || Number(form.discount) > 0" class="qbs-field">
              <label for="qbs-bill-discount">ส่วนลดท้ายบิล (บาท)</label>
              <input
                id="qbs-bill-discount"
                v-model.number="form.discount"
                type="number"
                min="0"
                step="0.01"
                inputmode="decimal"
                class="input qbs-input"
                placeholder="0.00"
                @focus="$event.target.select()"
              />
            </div>

            <div v-if="showNote || form.note" class="qbs-field">
              <label for="qbs-note">หมายเหตุ / เงื่อนไขเพิ่มเติม</label>
              <textarea
                id="qbs-note"
                v-model="form.note"
                rows="2"
                maxlength="1000"
                class="input qbs-input qbs-textarea"
                placeholder="เช่น จัดส่งฟรีตามรอบสายรถ POPSTAR · ยืนราคาตามกำหนด"
              ></textarea>
            </div>

            <div class="qbs-vat-box">
              <div class="qbs-vat-row">
                <span>รวมเป็นเงิน ({{ validItemsCount }} รายการ)</span>
                <b>฿{{ money(rawSubtotal) }}</b>
              </div>
              <div v-if="billDiscount > 0" class="qbs-vat-row disc">
                <span>หักส่วนลดท้ายบิล</span>
                <b>−฿{{ money(billDiscount) }}</b>
              </div>
              <div class="qbs-vat-row muted">
                <span>มูลค่าสินค้าก่อน VAT</span>
                <span>฿{{ money(beforeVat) }}</span>
              </div>
              <div class="qbs-vat-row muted">
                <span>ภาษีมูลค่าเพิ่ม 7% (รวมในราคา)</span>
                <span>฿{{ money(vatAmount) }}</span>
              </div>
              <div class="qbs-vat-row grand">
                <span>ยอดสุทธิทั้งสิ้น</span>
                <strong>฿{{ money(grandTotal) }}</strong>
              </div>
            </div>
          </div>
        </section>
      </div>

      <!-- Sticky Footer Total & Submit CTA -->
      <template #footer>
        <div class="qbs-footer">
          <div class="qbs-footer-total">
            <small>ยอดสุทธิ · {{ validItemsCount }} รายการ</small>
            <strong>฿{{ money(grandTotal) }}</strong>
          </div>
          <button type="button" class="btn qbs-submit-btn" :disabled="saving" @click="save">
            {{ saving ? 'กำลังบันทึก…' : '✓ สร้างใบเสนอราคา' }}
          </button>
        </div>
      </template>
    </FullScreenMobileForm>

    <!-- Nested Visual Multi-Add / Swap Catalog Picker -->
    <QuotationCatalogPicker
      :open="pickerOpen"
      :mode="pickerMode"
      :existing-items="form.items"
      :swap-label="swapTargetLabel"
      @close="closePicker"
      @apply-batch="handleApplyBatch"
      @select-single="handleSwapSingle"
    />
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import FullScreenMobileForm from '../../../shared/components/FullScreenMobileForm.vue';
import NiceDateInput from '../../../shared/components/NiceDateInput.vue';
import QuotationCatalogPicker from './QuotationCatalogPicker.vue';
import { toast } from '../../../shared/composables/useUiStore.js';
import { crmGet, crmMutate, money } from '../composables/useCrmSession.js';

const props = defineProps({
  open: { type: Boolean, default: false },
  initialData: { type: Object, default: null },
});

const emit = defineEmits(['close', 'saved']);

const VALIDITY_OPTIONS = [7, 15, 30];
const THAI_SHORT_MONTHS = [
  'ม.ค.',
  'ก.พ.',
  'มี.ค.',
  'เม.ย.',
  'พ.ค.',
  'มิ.ย.',
  'ก.ค.',
  'ส.ค.',
  'ก.ย.',
  'ต.ค.',
  'พ.ย.',
  'ธ.ค.',
];

let rowSeq = 0;

function dateAfter(days) {
  const d = new Date();
  d.setDate(d.getDate() + days);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function daysUntil(isoDate) {
  if (!isoDate) return 15;
  const today = new Date(dateAfter(0));
  const target = new Date(isoDate);
  const diff = Math.round((target - today) / 86400000);
  if (!Number.isFinite(diff)) return 15;
  return Math.min(90, Math.max(1, diff));
}

function thaiDateShort(isoDate) {
  if (!isoDate || !/^\d{4}-\d{2}-\d{2}$/.test(isoDate)) return '-';
  const [y, m, d] = isoDate.split('-').map(Number);
  return `${d} ${THAI_SHORT_MONTHS[m - 1]} ${String(y + 543).slice(-2)}`;
}

function fmtQty(v) {
  const n = Number(v);
  if (!Number.isFinite(n)) return '';
  return Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/\.?0+$/, '');
}

function createEmptyForm() {
  return {
    erp_customer_id: null,
    customer_name: '',
    walk_in_name: '',
    customer_phone: '',
    customer_address: '',
    valid_until: dateAfter(15),
    discount: 0,
    note: '',
    items: [],
  };
}

const form = ref(createEmptyForm());
const pickedCode = ref('');
const pickedProvince = ref('');
const customerExpanded = ref(true);
const addressExpanded = ref(false);
const showManualWalkIn = ref(false);
const showBillDiscount = ref(false);
const showNote = ref(false);
const saving = ref(false);
const failedImages = ref(new Set());

// Customer search state
const customerSearch = ref('');
const customerResults = ref([]);
const leadResults = ref([]);
const customerLoading = ref(false);
const customerResultsOpen = ref(false);
let custTimer = null;
let custController = null;
let custSeq = 0;

// Catalog picker state
const pickerOpen = ref(false);
const pickerMode = ref('batch');
const swapIndex = ref(-1);
let pickerClosedAt = 0;

const activeCustomerName = computed(() =>
  form.value.erp_customer_id ? form.value.customer_name : form.value.walk_in_name.trim()
);
const hasCustomer = computed(() => Boolean(activeCustomerName.value));
const activeValidDays = computed(() => daysUntil(form.value.valid_until));
const sheetTitle = computed(() =>
  props.initialData?.quote_no ? `ทำซ้ำ ${props.initialData.quote_no}` : 'สร้างใบเสนอราคา'
);

const validItemsCount = computed(() => form.value.items.filter((r) => String(r.product_name || '').trim()).length);

const isDirty = computed(() =>
  Boolean(
    form.value.erp_customer_id ||
    form.value.walk_in_name.trim() ||
    form.value.customer_phone.trim() ||
    form.value.customer_address.trim() ||
    form.value.note.trim() ||
    Number(form.value.discount) > 0 ||
    form.value.items.length > 0
  )
);

const swapTargetLabel = computed(() => {
  if (pickerMode.value !== 'swap' || swapIndex.value < 0) return '';
  return form.value.items[swapIndex.value]?.product_name || '';
});

function lineAmount(row) {
  const gross = Math.max(0, (Number(row.qty) || 0) * (Number(row.unit_price) || 0));
  const disc = Math.min(gross, Math.max(0, Number(row.line_discount) || 0));
  return Math.round((gross - disc) * 100) / 100;
}

const rawSubtotal = computed(() => Math.round(form.value.items.reduce((sum, r) => sum + lineAmount(r), 0) * 100) / 100);
const billDiscount = computed(() => Math.min(rawSubtotal.value, Math.max(0, Number(form.value.discount) || 0)));
const grandTotal = computed(() => Math.max(0, Math.round((rawSubtotal.value - billDiscount.value) * 100) / 100));
const vatAmount = computed(() => Math.round(((grandTotal.value * 7) / 107) * 100) / 100);
const beforeVat = computed(() => Math.round((grandTotal.value - vatAmount.value) * 100) / 100);

function hasRowRealImage(row) {
  return Boolean(row?.image_url) && !failedImages.value.has(row.image_url);
}

function hasRowFallbackImage(row) {
  return Boolean(row?.fallback_image_url) && !failedImages.value.has(row.fallback_image_url);
}

function markImageFailed(url) {
  if (!url) return;
  const next = new Set(failedImages.value);
  next.add(url);
  failedImages.value = next;
}

function handleBuilderClose() {
  if (pickerOpen.value || Date.now() - pickerClosedAt < 100) return;
  emit('close');
}

function closePicker() {
  pickerClosedAt = Date.now();
  pickerOpen.value = false;
  swapIndex.value = -1;
}

function openBatchPicker() {
  pickerMode.value = 'batch';
  swapIndex.value = -1;
  pickerOpen.value = true;
}

function openSwapPicker(idx) {
  pickerMode.value = 'swap';
  swapIndex.value = idx;
  pickerOpen.value = true;
}

function addManualRow() {
  form.value.items.push({
    key: ++rowSeq,
    is_manual: true,
    erp_product_code: '',
    product_name: '',
    unit: 'ชิ้น',
    qty: 1,
    unit_price: 0,
    line_discount: 0,
    show_discount: false,
    image_url: null,
    fallback_image_url: null,
    has_real_image: false,
    unit_options: [],
  });
}

function removeRow(idx) {
  form.value.items.splice(idx, 1);
}

function stepQty(row, delta) {
  const next = Math.max(1, Math.round(((Number(row.qty) || 0) + delta) * 1000) / 1000);
  row.qty = next;
}

function switchRowUnit(row, u) {
  row.unit = u.unit;
  row.unit_price = Number(u.price || 0);
}

function handleApplyBatch(entries) {
  for (const entry of entries || []) {
    const code = entry.product?.erp_product_code || '';
    const unitName = entry.unit?.unit || '';
    const existing = form.value.items.find((r) => !r.is_manual && r.erp_product_code === code && r.unit === unitName);
    if (existing) {
      existing.qty = Math.round(((Number(existing.qty) || 0) + Number(entry.qty || 1)) * 1000) / 1000;
      if (!existing.image_url && entry.product?.image_url) existing.image_url = entry.product.image_url;
      if (!existing.fallback_image_url && entry.product?.fallback_image_url) {
        existing.fallback_image_url = entry.product.fallback_image_url;
        existing.has_real_image = Boolean(entry.product.has_real_image);
      }
      if (!existing.unit_options?.length && entry.product?.unit_options?.length) {
        existing.unit_options = entry.product.unit_options;
      }
    } else {
      form.value.items.push({
        key: ++rowSeq,
        is_manual: false,
        erp_product_code: code,
        product_name: entry.product.product_name,
        unit: unitName,
        qty: Number(entry.qty || 1),
        unit_price: Number(entry.unit?.price || 0),
        line_discount: 0,
        show_discount: false,
        image_url: entry.product.image_url || null,
        fallback_image_url: entry.product.fallback_image_url || null,
        has_real_image: Boolean(entry.product.has_real_image),
        unit_options: entry.product.unit_options || [],
      });
    }
  }
}

function handleSwapSingle({ product, unit }) {
  const idx = swapIndex.value;
  if (idx >= 0 && form.value.items[idx]) {
    Object.assign(form.value.items[idx], {
      is_manual: false,
      erp_product_code: product.erp_product_code || '',
      product_name: product.product_name,
      unit: unit.unit || '',
      unit_price: Number(unit.price || 0),
      image_url: product.image_url || null,
      fallback_image_url: product.fallback_image_url || null,
      has_real_image: Boolean(product.has_real_image),
      unit_options: product.unit_options || [],
    });
  }
  closePicker();
}

function setValidDays(days) {
  form.value.valid_until = dateAfter(days);
}

/* ---------------- Fast Customer Lookup (picker=1) ---------------- */
async function fetchCustomers(q) {
  if (custController) custController.abort();
  custController = new AbortController();
  const mine = ++custSeq;
  customerLoading.value = true;
  try {
    const params = new URLSearchParams({ picker: '1', include_leads: '1', per_page: '20' });
    if (q) params.set('q', q);
    const res = await crmGet(`/customers?${params.toString()}`, { signal: custController.signal });
    if (mine !== custSeq) return;
    customerResults.value = Array.isArray(res) ? res : res?.data || [];
    leadResults.value = Array.isArray(res?.leads) ? res.leads : [];
  } catch (err) {
    if (err?.name === 'AbortError' || mine !== custSeq) return;
    customerResults.value = [];
    leadResults.value = [];
  } finally {
    if (mine === custSeq) customerLoading.value = false;
  }
}

function onCustomerFocus() {
  customerResultsOpen.value = true;
  if (!customerResults.value.length && !customerLoading.value) {
    fetchCustomers(customerSearch.value.trim());
  }
}

function clearCustomerSearch() {
  customerSearch.value = '';
  fetchCustomers('');
}

watch(customerSearch, (val) => {
  if (!props.open || form.value.erp_customer_id) return;
  clearTimeout(custTimer);
  const trimmed = val.trim();
  if (trimmed || customerResultsOpen.value) {
    customerResultsOpen.value = true;
    custTimer = setTimeout(() => fetchCustomers(trimmed), 220);
  }
});

function pickCustomer(c) {
  form.value.erp_customer_id = c.id;
  form.value.customer_name = c.customer_name;
  form.value.walk_in_name = '';
  if (c.phone && !form.value.customer_phone) form.value.customer_phone = c.phone;
  if (c.address && !form.value.customer_address) {
    form.value.customer_address = c.address;
    addressExpanded.value = true;
  }
  pickedCode.value = c.erp_customer_code || '';
  pickedProvince.value = c.province || '';
  customerSearch.value = '';
  customerResultsOpen.value = false;
  showManualWalkIn.value = false;
  customerExpanded.value = false;
}

function pickLeadCustomer(lead) {
  form.value.erp_customer_id = null;
  form.value.customer_name = '';
  form.value.walk_in_name = lead.customer_name || '';
  if (lead.phone && !form.value.customer_phone) form.value.customer_phone = lead.phone;
  if (lead.address && !form.value.customer_address) {
    form.value.customer_address = lead.address;
    addressExpanded.value = true;
  }
  pickedCode.value = 'Lead';
  pickedProvince.value = lead.province || '';
  customerSearch.value = '';
  customerResultsOpen.value = false;
  showManualWalkIn.value = true;
  customerExpanded.value = false;
}

function useWalkInFromSearch() {
  const name = customerSearch.value.trim();
  if (!name) return;
  form.value.erp_customer_id = null;
  form.value.customer_name = '';
  form.value.walk_in_name = name;
  pickedCode.value = '';
  pickedProvince.value = '';
  customerSearch.value = '';
  customerResultsOpen.value = false;
  showManualWalkIn.value = true;
  customerExpanded.value = false;
}

function clearCustomer() {
  form.value.erp_customer_id = null;
  form.value.customer_name = '';
  pickedCode.value = '';
  pickedProvince.value = '';
  customerResultsOpen.value = true;
  fetchCustomers('');
}

/* ---------------- Hydrate & Enrich Initial Data ---------------- */
async function enrichDuplicatedItems(items) {
  const codes = [...new Set(items.map((r) => r.erp_product_code).filter(Boolean))].slice(0, 15);
  for (const code of codes) {
    if (!props.open) return;
    try {
      const res = await crmGet(`/product-catalog?q=${encodeURIComponent(code)}&per_page=10`);
      const match = (res?.grouped_products || []).find((p) => p.erp_product_code === code);
      if (!match) continue;
      const unitOptions = [match.small_unit, ...(match.extra_units || []), match.large_unit]
        .filter((u) => u && u.unit)
        .map((u) => ({ unit: u.unit, price: Number(u.price || 0), unit_qty: Number(u.unit_qty || 1) }));
      for (const row of form.value.items) {
        if (row.erp_product_code === code) {
          row.image_url = match.image_url || match.images?.[0]?.url || null;
          row.fallback_image_url = match.fallback_image_url || null;
          row.has_real_image = Boolean(match.has_real_image);
          if (!row.unit_options?.length) row.unit_options = unitOptions;
        }
      }
    } catch {
      // Enrichment is optional; keep existing row data cleanly.
    }
  }
}

function applyInitialData(src) {
  form.value = createEmptyForm();
  pickedCode.value = '';
  pickedProvince.value = '';
  customerSearch.value = '';
  customerResults.value = [];
  leadResults.value = [];
  customerResultsOpen.value = false;
  showManualWalkIn.value = false;
  addressExpanded.value = false;
  showBillDiscount.value = false;
  showNote.value = false;
  pickerOpen.value = false;

  if (!src) {
    customerExpanded.value = true;
    return;
  }

  if (src.erp_customer_id) {
    form.value.erp_customer_id = Number(src.erp_customer_id);
    form.value.customer_name = src.customer_name || '';
    pickedCode.value = src.erp_customer_code || '';
    pickedProvince.value = src.province || '';
  } else if (src.walk_in_name || src.customer_name) {
    form.value.walk_in_name = src.walk_in_name || src.customer_name || '';
    showManualWalkIn.value = true;
  }

  form.value.customer_phone = src.customer_phone || '';
  form.value.customer_address = src.customer_address || '';
  if (form.value.customer_address) addressExpanded.value = true;

  form.value.note = src.note || '';
  if (form.value.note) showNote.value = true;

  form.value.discount = Number(src.discount || 0);
  if (form.value.discount > 0) showBillDiscount.value = true;

  if (src.valid_days) {
    form.value.valid_until = dateAfter(Math.min(90, Math.max(1, Number(src.valid_days))));
  }

  if (Array.isArray(src.items) && src.items.length) {
    form.value.items = src.items.map((it) => ({
      key: ++rowSeq,
      is_manual: !it.erp_product_code,
      erp_product_code: it.erp_product_code || '',
      product_name: it.product_name || '',
      unit: it.unit || '',
      qty: Number(it.qty || 1),
      unit_price: Number(it.unit_price || 0),
      line_discount: Number(it.line_discount || 0),
      show_discount: Number(it.line_discount || 0) > 0,
      image_url: it.image_url || null,
      fallback_image_url: it.fallback_image_url || null,
      has_real_image: Boolean(it.has_real_image),
      unit_options: it.unit_options || [],
    }));
    enrichDuplicatedItems(form.value.items);
  }

  customerExpanded.value = !hasCustomer.value;
}

watch(
  () => [props.open, props.initialData],
  ([isOpen]) => {
    if (isOpen) {
      applyInitialData(props.initialData);
    } else {
      clearTimeout(custTimer);
      if (custController) custController.abort();
      pickerOpen.value = false;
    }
  },
  { immediate: true }
);

onBeforeUnmount(() => {
  clearTimeout(custTimer);
  if (custController) custController.abort();
});

/* ---------------- Submit ---------------- */
async function save() {
  const name = activeCustomerName.value;
  if (!name) {
    customerExpanded.value = true;
    toast.warning('กรุณาเลือกลูกค้าจากทะเบียน หรือใส่ชื่อลูกค้า');
    return;
  }

  const rows = form.value.items.filter((r) => String(r.product_name || '').trim());
  if (!rows.length) {
    toast.warning('กรุณาเลือกสินค้าอย่างน้อย 1 รายการ');
    return;
  }
  if (rows.some((r) => !(Number(r.qty) > 0))) {
    toast.warning('กรุณาใส่จำนวนสินค้าให้มากกว่า 0');
    return;
  }

  saving.value = true;
  try {
    const saved = await crmMutate('/quotations', 'POST', {
      erp_customer_id: form.value.erp_customer_id || null,
      customer_name: name,
      customer_phone: form.value.customer_phone.trim() || null,
      customer_address: form.value.customer_address.trim() || null,
      note: form.value.note.trim() || null,
      discount: billDiscount.value,
      valid_days: activeValidDays.value,
      items: rows.map((r) => ({
        erp_product_code: r.erp_product_code || null,
        product_name: String(r.product_name).trim(),
        unit: String(r.unit || '').trim() || null,
        qty: Number(r.qty),
        unit_price: Math.max(0, Number(r.unit_price) || 0),
        line_discount: Math.max(0, Number(r.line_discount) || 0),
      })),
    });
    toast.success(`สร้างใบเสนอราคา ${saved.quote_no} แล้ว`);
    emit('saved', saved);
  } catch (err) {
    toast.error('บันทึกใบเสนอราคาไม่สำเร็จ', err);
  } finally {
    saving.value = false;
  }
}
</script>

<style scoped>
.qbs-body {
  display: grid;
  gap: 14px;
}

.qbs-section {
  display: grid;
  gap: 10px;
}

.qbs-card {
  background: #ffffff;
  border: 1px solid #dbe4ef;
  border-radius: 16px;
  padding: 14px;
  display: grid;
  gap: 12px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
}

.qbs-card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.qbs-card-head strong {
  font-size: 15px;
  color: #0f172a;
}

.qbs-collapse-btn,
.qbs-edit-cust-btn,
.qbs-clear-cust-btn {
  min-height: 44px;
  padding: 8px 14px;
  font-size: 13.5px;
  flex-shrink: 0;
}

.qbs-cust-summary {
  background: #eff6ff;
  border: 1px solid #93c5fd;
  border-radius: 16px;
  padding: 10px 12px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  cursor: pointer;
}

.qbs-cust-summary-main {
  flex: 1;
  min-width: 0;
  display: grid;
  gap: 3px;
}

.qbs-cust-summary-top {
  display: flex;
  align-items: center;
  gap: 7px;
  min-width: 0;
}

.qbs-cust-summary-name {
  font-size: 14.5px;
  color: #0f172a;
  overflow-wrap: anywhere;
}

.qbs-cust-summary-meta {
  font-size: 12.5px;
  color: #475569;
}

.qbs-cust-badge {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: 6px;
  font-size: 11.5px;
  font-weight: 700;
  white-space: nowrap;
  flex-shrink: 0;
}

.qbs-cust-badge.erp {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  background: #dbeafe;
  color: #0369a1;
}

.qbs-cust-badge.walkin {
  background: #fef3c7;
  color: #92400e;
}

.qbs-picked-box {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 12px;
  border: 1px solid #93c5fd;
  background: #f0f9ff;
}

.qbs-picked-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  flex: 1;
}

.qbs-picked-name {
  font-size: 14.5px;
  overflow-wrap: anywhere;
}

.qbs-field {
  display: grid;
  gap: 5px;
}

.qbs-field label {
  font-size: 13px;
  font-weight: 600;
  color: #334155;
}

.qbs-label-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
}

.qbs-text-link {
  border: 0;
  background: transparent;
  color: var(--blue);
  font-size: 13px;
  font-weight: 600;
  min-height: 44px;
  padding: 0 8px;
}

.qbs-input {
  width: 100%;
  min-height: 44px;
  font-size: 16px;
}

.qbs-textarea {
  min-height: 70px;
  resize: vertical;
}

.qbs-search-pill input.qbs-input {
  min-height: 46px;
  font-size: 16px;
  padding: 10px 48px 10px 38px;
}

.qbs-input::-webkit-search-cancel-button {
  -webkit-appearance: none;
  appearance: none;
}

.qbs-clear-ico {
  position: absolute;
  right: 2px;
  top: 50%;
  transform: translateY(-50%);
  width: 44px;
  height: 44px;
  border: 0;
  background: transparent;
  display: grid;
  place-items: center;
  padding: 0;
}

.qbs-clear-ico span {
  width: 28px;
  height: 28px;
  border-radius: 999px;
  background: #e2e8f0;
  color: #334155;
  font-size: 12px;
  font-weight: 700;
  display: grid;
  place-items: center;
}

.qbs-cust-results {
  border: 1px solid #cbd5e1;
  border-radius: 14px;
  background: #f8fafc;
  max-height: 240px;
  overflow-y: auto;
  display: grid;
}

.qbs-walkin-opt,
.qbs-cust-opt {
  width: 100%;
  text-align: left;
  border: 0;
  border-bottom: 1px solid #e2e8f0;
  background: #ffffff;
  padding: 10px 12px;
  min-height: 48px;
  display: grid;
  gap: 3px;
}

.qbs-walkin-opt {
  display: flex;
  align-items: center;
  gap: 8px;
  background: #fffbeb;
  color: #92400e;
  font-size: 14px;
}

.qbs-walkin-plus {
  width: 24px;
  height: 24px;
  border-radius: 999px;
  background: #f59e0b;
  color: #ffffff;
  font-weight: 800;
  display: grid;
  place-items: center;
  flex-shrink: 0;
}

.qbs-cust-opt:last-child {
  border-bottom: 0;
}

.qbs-cust-opt:active {
  background: #eff6ff;
}

.qbs-cust-opt-top {
  display: flex;
  align-items: center;
  gap: 7px;
  flex-wrap: wrap;
}

.qbs-cust-hint {
  padding: 12px;
  font-size: 13px;
  color: var(--muted);
}

.qbs-walkin-trigger-row {
  display: flex;
  justify-content: flex-start;
}

.qbs-mini-pill {
  min-height: 44px;
  padding: 8px 14px;
  font-size: 13.5px;
}

.qbs-cust-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.qbs-validity-chips {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}

.qbs-chip-btn {
  flex: 1 1 80px;
  min-height: 44px;
  padding: 8px 12px;
  border-radius: 999px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #334155;
  font-size: 13.5px;
  font-weight: 600;
}

.qbs-chip-btn.active {
  background: #0284c7;
  border-color: #0284c7;
  color: #ffffff;
}

/* Line Items */
.qbs-items-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.qbs-items-header h4 {
  margin: 0;
  font-size: 15.5px;
  color: #0f172a;
}

.qbs-items-actions {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}

.qbs-add-manual-btn,
.qbs-add-catalog-btn {
  min-height: 44px;
  padding: 8px 14px;
}

.qbs-empty-items {
  background: #ffffff;
  border: 1.5px dashed #93c5fd;
  border-radius: 16px;
  padding: 26px 16px;
  text-align: center;
  display: grid;
  gap: 8px;
  justify-items: center;
}

.qbs-empty-title {
  margin: 0;
  font-size: 15.5px;
  font-weight: 700;
  color: #0f172a;
}

.qbs-open-cat-hero {
  min-height: 48px;
  padding: 10px 22px;
  font-size: 15px;
}

.qbs-items-list {
  display: grid;
  gap: 10px;
}

.qbs-item-card {
  background: #ffffff;
  border: 1px solid #dbe4ef;
  border-radius: 16px;
  padding: 12px;
  display: grid;
  gap: 10px;
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.03);
}

.qbs-item-top {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  min-width: 0;
}

.qbs-item-thumb-wrap {
  position: relative;
  width: 48px;
  height: 48px;
  flex: 0 0 48px;
}

.qbs-item-thumb {
  display: block;
  width: 48px;
  height: 48px;
  border-radius: 8px;
  object-fit: cover;
  border: 1px solid #cbd5e1;
  background: #ffffff;
}

.qbs-item-thumb-empty {
  display: grid;
  place-items: center;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  font-size: 20px;
}

.qbs-item-fb-dot {
  position: absolute;
  right: 2px;
  bottom: 2px;
  padding: 0 4px;
  border-radius: 3px;
  background: rgba(15, 23, 42, 0.78);
  color: #ffffff;
  font-size: 8.5px;
  font-weight: 700;
  line-height: 1.3;
  pointer-events: none;
}

.qbs-item-title-col {
  flex: 1;
  min-width: 0;
  display: grid;
  gap: 4px;
}

.qbs-item-name {
  font-size: 14.5px;
  line-height: 1.35;
  color: #0f172a;
  overflow-wrap: anywhere;
}

.qbs-item-tags {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.qbs-sku {
  display: inline-flex;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 11.5px;
  font-weight: 700;
  color: #0369a1;
  background: #eff6ff;
  border: 1px solid #dbeafe;
  border-radius: 6px;
  padding: 1px 6px;
  white-space: nowrap;
}

.qbs-manual-badge,
.qbs-unit-tag {
  font-size: 11.5px;
  font-weight: 600;
  color: #475569;
  background: #f1f5f9;
  border-radius: 6px;
  padding: 1px 7px;
}

.qbs-item-top-btns {
  display: flex;
  align-items: center;
  gap: 4px;
  flex-shrink: 0;
}

.qbs-swap-btn {
  min-height: 44px;
  padding: 6px 10px;
  font-size: 12.5px;
}

.qbs-del-btn {
  width: 44px;
  min-width: 44px;
  height: 44px;
  min-height: 44px;
  border: 1px solid #fecdd3;
  background: #fff1f2;
  color: #be123c;
  border-radius: 10px;
  font-size: 15px;
  font-weight: 700;
  display: grid;
  place-items: center;
  padding: 0;
}

.qbs-unit-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.qbs-unit-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-height: 44px;
  padding: 6px 12px;
  border-radius: 999px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #334155;
  font-size: 13px;
  font-weight: 600;
}

.qbs-unit-pill.active {
  background: #0284c7;
  border-color: #0284c7;
  color: #ffffff;
}

.qbs-unit-qty {
  font-size: 11px;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(15, 23, 42, 0.08);
}

.qbs-unit-pill.active .qbs-unit-qty {
  background: rgba(255, 255, 255, 0.22);
}

.qbs-item-controls {
  display: grid;
  grid-template-columns: 1.25fr 1fr;
  gap: 10px;
  align-items: end;
}

.qbs-ctrl-label {
  display: block;
  font-size: 12px;
  font-weight: 600;
  color: var(--muted);
  margin-bottom: 4px;
}

.qbs-stepper {
  display: flex;
  align-items: stretch;
  gap: 4px;
}

.qbs-step-btn {
  width: 44px;
  min-width: 44px;
  height: 44px;
  min-height: 44px;
  border-radius: 12px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #0f172a;
  font-size: 20px;
  font-weight: 700;
  display: grid;
  place-items: center;
  padding: 0;
  flex-shrink: 0;
}

.qbs-step-btn:active:not(:disabled) {
  background: #e0f2fe;
}

.qbs-qty-input {
  min-width: 0;
  text-align: center;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  padding-inline: 6px;
}

.qbs-price-input {
  text-align: right;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.qbs-item-foot {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 10px;
  padding-top: 8px;
  border-top: 1px solid #f1f5f9;
}

.qbs-line-disc-slot {
  flex: 1;
  min-width: 0;
}

.qbs-disc-input {
  max-width: 150px;
  text-align: right;
}

.qbs-mini-disc-btn {
  min-height: 44px;
  padding: 6px 12px;
  font-size: 12.5px;
}

.qbs-line-subtotal {
  text-align: right;
  flex-shrink: 0;
}

.qbs-line-subtotal strong {
  font-size: 16.5px;
  font-weight: 800;
  color: #0f172a;
  font-variant-numeric: tabular-nums;
}

/* Totals & Sticky Footer */
.qbs-extra-toggles {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}

.qbs-toggle-pill {
  min-height: 44px;
  flex: 1 1 140px;
  font-size: 13.5px;
}

.qbs-toggle-pill.active {
  background: #dbeafe;
  border-color: #93c5fd;
  color: #0369a1;
}

.qbs-vat-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 12px;
  display: grid;
  gap: 6px;
}

.qbs-vat-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  font-size: 13.5px;
  font-variant-numeric: tabular-nums;
}

.qbs-vat-row.disc b {
  color: var(--red);
}

.qbs-vat-row.grand {
  border-top: 1.5px solid #cbd5e1;
  padding-top: 8px;
  margin-top: 2px;
  font-size: 16px;
  color: #0f172a;
}

.qbs-vat-row.grand strong {
  font-size: 18px;
  color: #0369a1;
}

.qbs-footer {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.qbs-footer-total {
  display: grid;
  min-width: 0;
}

.qbs-footer-total small {
  font-size: 12px;
  color: var(--muted);
}

.qbs-footer-total strong {
  font-size: 19px;
  font-weight: 800;
  color: #0f172a;
  font-variant-numeric: tabular-nums;
}

.qbs-submit-btn {
  min-height: 48px;
  padding: 10px 24px;
  border-radius: 12px;
  background: linear-gradient(135deg, #1aa36f, #168a65);
  border-color: #168a65;
  color: #ffffff;
  font-size: 15.5px;
  font-weight: 700;
  box-shadow: 0 4px 12px rgba(22, 138, 101, 0.24);
  flex-shrink: 0;
}

@media (max-width: 640px) {
  .qbs-cust-grid,
  .qbs-item-controls {
    grid-template-columns: 1fr;
  }

  .qbs-footer {
    flex-direction: row;
    align-items: center;
  }

  .qbs-submit-btn {
    padding: 10px 18px;
  }
}
</style>
