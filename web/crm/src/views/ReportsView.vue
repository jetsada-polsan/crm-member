<template>
  <div>
    <PageHeader
      title="รายงานยอดขาย & การออกตลาด"
      subtitle="ยอดขายจริงก่อน VAT (ไม่รวมใบจอง หักใบลดหนี้) ส่งออกไฟล์หรือพิมพ์รายงาน"
    >
      <template #secondary>
        <a :href="reconUrl('csv')" class="btn">⬇ ยอดขาย (CSV)</a>
        <a :href="fieldUrl('csv')" class="btn light">⬇ เข้าพบ (CSV)</a>
      </template>
      <template #primary>
        <a :href="fieldUrl('print')" target="_blank" class="btn primary">🖨 พิมพ์รายงานเข้าพบ</a>
      </template>
    </PageHeader>

    <VisitPresentationPanel />

    <div class="card panel-pad" style="margin-bottom: 16px">
      <div class="section-head" style="padding: 0 0 10px">
        <div>
          <h3 style="margin: 0">ช่วงเวลาของรายงาน</h3>
          <div class="small muted">ใช้กับตารางยอดซื้อและสรุปการเข้าพบด้านล่าง (แยกจากช่วงเวลาของสไลด์ด้านบน)</div>
        </div>
      </div>
      <DateRangePicker v-model:from="from" v-model:to="to" />
      <p v-if="period === 'day' && rangeDays > 31" class="small error">
        รายวันแสดงได้ไม่เกิน 31 วัน กรุณาลดช่วงวันที่หรือเลือกแสดงยอดรายเดือน
      </p>
    </div>

    <section class="card panel-pad" style="margin-bottom: 16px">
      <div class="section-head" style="padding: 0 0 12px">
        <div>
          <h3 style="margin: 0">ยอดซื้อสุทธิรายลูกค้า</h3>
          <div class="small muted">ยอดก่อน VAT หลังหักคืน เริ่ม 1 มกราคม 2569</div>
        </div>
      </div>
      <div class="notice" style="margin-bottom: 12px">
        ยอดขายจริงก่อน VAT หลังหักลดหนี้ 308 (ไม่รวมใบจอง 207) — คลิกแถวสาย/พนักงานขายด้านล่างเพื่อกรองรายลูกค้าได้ทันที
      </div>
      <div class="head-filter" style="margin-bottom: 12px; flex-wrap: wrap">
        <div>
          <label class="small muted" style="display: block">สาย/พื้นที่ (ARLINE)</label>
          <select v-model="routeCode">
            <option value="">ทุกสาย</option>
            <option v-for="r in dimensions?.routes || []" :key="r.route_code" :value="r.route_code">
              [{{ r.route_code }}] {{ r.route_name || 'ไม่ระบุชื่อ' }}
            </option>
          </select>
        </div>
        <div v-if="isManager">
          <label class="small muted" style="display: block">พนักงานขาย (Bplus)</label>
          <select v-model="salespersonCode">
            <option value="">ทุกคน</option>
            <option v-for="sp in dimensions?.salespersons || []" :key="sp.salesperson_code" :value="sp.salesperson_code">
              [{{ sp.salesperson_code }}] {{ sp.salesperson_name || 'ไม่ระบุชื่อ' }}
            </option>
          </select>
        </div>
        <div>
          <label class="small muted" style="display: block">แสดงยอด</label>
          <select v-model="period">
            <option value="day">รายวัน</option>
            <option value="month">รายเดือน</option>
          </select>
        </div>
        <div>
          <label class="small muted" style="display: block">ค้นหาร้าน / รหัส ERP</label>
          <input v-model="customerSearch" placeholder="ชื่อร้านหรือรหัสลูกค้า" />
        </div>
        <div v-if="routeCode || salespersonCode || customerSearch" style="align-self: flex-end">
          <button type="button" class="btn light" @click="clearMatrixFilters">ล้างตัวกรอง</button>
        </div>
      </div>

      <div v-if="!matrixRangeValid" class="placeholder">กรุณาเลือกช่วงวันที่ให้เหมาะกับรายงาน</div>
      <div v-else-if="matrixLoading && !matrix" class="placeholder">กำลังอ่านยอดจาก ERP mirror…</div>
      <div v-else-if="matrixError" class="error" role="alert">
        โหลดตารางยอดขายรายวันไม่สำเร็จ: {{ matrixErrorMessage?.message || 'ตรวจการเชื่อมต่อและลองรีเฟรช' }}
      </div>
      <template v-else>
        <!-- Compact Summary + Route / Salesperson Breakdown (zero extra API calls) -->
        <div v-if="matrix?.summary" class="matrix-summary-bar">
          <div class="matrix-summary-stats">
            <span class="tag blue">
              ซื้อสุทธิรวม {{ fmt(matrix.summary.net_purchase_before_vat) }} ฿
            </span>
            <span class="small muted">
              {{ fmt(matrix.summary.customer_count || 0) }} ร้าน ·
              {{ fmt(matrix.summary.sale_invoice_count || 0) }} บิลขาย
              <template v-if="Number(matrix.summary.return_count || 0) > 0">
                · ลดหนี้ {{ fmt(matrix.summary.return_count) }} ใบ ({{ fmt(matrix.summary.return_amount_before_vat) }} ฿)
              </template>
            </span>
            <span v-if="matrixFetching" class="tag orange">กำลังอัปเดต…</span>
          </div>
          <div class="matrix-summary-tabs">
            <button
              type="button"
              class="btn"
              :class="summaryTab === 'route' ? 'primary' : 'light'"
              @click="summaryTab = summaryTab === 'route' ? 'hide' : 'route'"
            >
              🗺 สรุปตามสาย ({{ (matrix?.by_route || []).length }})
            </button>
            <button
              type="button"
              class="btn"
              :class="summaryTab === 'salesperson' ? 'primary' : 'light'"
              @click="summaryTab = summaryTab === 'salesperson' ? 'hide' : 'salesperson'"
            >
              🧑‍💼 สรุปตามเซลล์ ({{ (matrix?.by_salesperson || []).length }})
            </button>
          </div>
        </div>

        <div
          v-if="summaryTab === 'route' && (matrix?.by_route || []).length"
          class="table-wrap mb-md"
          style="max-height: 280px; overflow: auto"
        >
          <table class="table matrix-breakdown-table">
            <thead>
              <tr>
                <th>สาย/พื้นที่ (คลิกเพื่อกรอง)</th>
                <th style="text-align: right">ลูกค้า</th>
                <th style="text-align: right">บิลขาย</th>
                <th style="text-align: right">ขายก่อนคืน</th>
                <th style="text-align: right">ลดหนี้</th>
                <th style="text-align: right">ซื้อสุทธิก่อน VAT</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="r in matrix.by_route"
                :key="`br-${r.route_code || 'blank'}`"
                :class="['breakdown-row', { selected: routeCode !== '' && routeCode === r.route_code, clickable: Boolean(r.route_code) }]"
                @click="r.route_code && toggleRouteFilter(r.route_code)"
              >
                <td>
                  <b>[{{ r.route_code || '—' }}] {{ r.route_name || 'ไม่ระบุพื้นที่' }}</b>
                  <span v-if="routeCode !== '' && routeCode === r.route_code" class="tag blue" style="margin-left: 6px">กำลังกรอง</span>
                </td>
                <td style="text-align: right">{{ fmt(r.customer_count) }}</td>
                <td style="text-align: right">{{ fmt(r.sale_invoice_count) }}</td>
                <td style="text-align: right">{{ fmt(r.gross_purchase_before_vat) }}</td>
                <td style="text-align: right; color: var(--red)">
                  {{ Number(r.return_amount_before_vat) ? `-${fmt(r.return_amount_before_vat)}` : '—' }}
                </td>
                <td style="text-align: right"><b>{{ fmt(r.net_purchase_before_vat) }}</b></td>
              </tr>
            </tbody>
          </table>
        </div>

        <div
          v-if="summaryTab === 'salesperson' && (matrix?.by_salesperson || []).length"
          class="table-wrap mb-md"
          style="max-height: 280px; overflow: auto"
        >
          <table class="table matrix-breakdown-table">
            <thead>
              <tr>
                <th>พนักงานขาย (SLDETAIL{{ isManager ? ' · คลิกเพื่อกรอง' : '' }})</th>
                <th style="text-align: right">ลูกค้า</th>
                <th style="text-align: right">บิลขาย</th>
                <th style="text-align: right">ขายก่อนคืน</th>
                <th style="text-align: right">ลดหนี้</th>
                <th style="text-align: right">ซื้อสุทธิก่อน VAT</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="sp in matrix.by_salesperson"
                :key="`bsp-${sp.salesperson_code}`"
                :class="[
                  'breakdown-row',
                  {
                    selected: salespersonCode !== '' && salespersonCode === sp.salesperson_code,
                    clickable: isManager && Boolean(sp.salesperson_code),
                  },
                ]"
                @click="isManager && sp.salesperson_code && toggleSalespersonFilter(sp.salesperson_code)"
              >
                <td>
                  <b>[{{ sp.salesperson_code }}] {{ sp.salesperson_name || 'ขายเอง' }}</b>
                  <span
                    v-if="salespersonCode !== '' && salespersonCode === sp.salesperson_code"
                    class="tag blue"
                    style="margin-left: 6px"
                    >กำลังกรอง</span
                  >
                </td>
                <td style="text-align: right">{{ fmt(sp.customer_count) }}</td>
                <td style="text-align: right">{{ fmt(sp.sale_invoice_count) }}</td>
                <td style="text-align: right">{{ fmt(sp.gross_purchase_before_vat) }}</td>
                <td style="text-align: right; color: var(--red)">
                  {{ Number(sp.return_amount_before_vat) ? `-${fmt(sp.return_amount_before_vat)}` : '—' }}
                </td>
                <td style="text-align: right"><b>{{ fmt(sp.net_purchase_before_vat) }}</b></td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="small muted" style="margin: 0 0 8px">
          พบ {{ fmt(matrix?.meta?.total_customers || 0) }} ร้าน · หน้า {{ matrix?.meta?.current_page || 1 }} /
          {{ matrix?.meta?.last_page || 1 }} · ช่วง {{ matrix?.filters?.from }} ถึง {{ matrix?.filters?.to }}
        </div>
        <div class="table-wrap desktop-table-only" style="max-height: 560px; overflow: auto">
          <table class="table" style="min-width: max-content">
            <thead>
              <tr>
                <th style="position: sticky; left: 0; z-index: 2; background: #f8fafc; min-width: 220px">ลูกค้า</th>
                <th>สาย/พื้นที่</th>
                <th v-for="day in matrix?.dates || []" :key="day">{{ dayLabel(day) }}</th>
                <th>ซื้อสุทธิ</th>
              </tr>
            </thead>
            <tbody>
              <template v-for="row in matrixRows" :key="row.key">
                <tr v-if="row.type === 'route'" style="background: #15233f; color: #fff">
                  <td :colspan="(matrix?.dates?.length || 0) + 3" style="font-weight: 700; padding: 9px 12px">
                    ▾ [{{ row.routeCode || '—' }}] {{ row.routeName || 'ไม่ระบุพื้นที่' }}
                    <span style="float: right; font-weight: 500"
                      >{{ fmt(row.customerCount) }} ร้าน · ซื้อสุทธิ {{ fmt(row.net) }} ฿</span
                    >
                  </td>
                </tr>
                <tr v-else>
                  <td style="position: sticky; left: 0; z-index: 1; background: #fff; min-width: 220px">
                    <b>{{ row.customer_name }}</b>
                    <div class="small muted">{{ row.erp_customer_code }}</div>
                  </td>
                  <td>[{{ row.route_code || '—' }}] {{ row.route_name || '' }}</td>
                  <td
                    v-for="day in matrix?.dates || []"
                    :key="day"
                    :style="{
                      color: Number(row[`day_${dayKey(day)}`]) < 0 ? 'var(--red)' : 'var(--ink)',
                      textAlign: 'right',
                    }"
                  >
                    {{ Number(row[`day_${dayKey(day)}`]) ? fmt(row[`day_${dayKey(day)}`]) : '—' }}
                  </td>
                  <td>
                    <b>{{ fmt(row.net_purchase_before_vat) }}</b>
                  </td>
                </tr>
              </template>
              <tr v-if="!(matrix?.data || []).length">
                <td :colspan="(matrix?.dates?.length || 0) + 3" class="placeholder">ไม่พบยอดซื้อจริงในช่วงและตัวกรองนี้</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="mob-cards">
          <template v-for="row in matrixRows" :key="`mm-${row.key}`">
            <div v-if="row.type === 'route'" class="notice" style="margin-bottom: 8px">
              <strong>[{{ row.routeCode || '—' }}] {{ row.routeName || 'ไม่ระบุพื้นที่' }}</strong>
              <div class="small">{{ fmt(row.customerCount) }} ร้าน · ซื้อสุทธิ {{ fmt(row.net) }} ฿</div>
            </div>
            <div v-else class="card mob-card">
              <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 8px">
                <strong>{{ row.customer_name }}</strong>
                <span class="tag blue">{{ fmt(row.net_purchase_before_vat) }} ฿</span>
              </div>
              <div class="small muted" style="margin-top: 4px">
                {{ row.erp_customer_code }} · [{{ row.route_code || '—' }}] {{ row.route_name || '' }}
              </div>
            </div>
          </template>
          <div v-if="!(matrix?.data || []).length" class="placeholder">ไม่พบยอดซื้อจริงในช่วงและตัวกรองนี้</div>
        </div>
        <div class="pager-btns mt-sm">
          <button type="button" class="btn light" :disabled="(matrix?.meta?.current_page || 1) <= 1" @click="page--">
            ก่อนหน้า
          </button>
          <span class="small muted">{{ matrix?.meta?.current_page || 1 }} / {{ matrix?.meta?.last_page || 1 }}</span>
          <button
            type="button"
            class="btn light"
            :disabled="(matrix?.meta?.current_page || 1) >= (matrix?.meta?.last_page || 1)"
            @click="page++"
          >
            ถัดไป
          </button>
        </div>
      </template>
    </section>

    <section v-if="false && isManager" class="card panel-pad" style="margin-bottom: 16px">
      <h3 style="margin-top: 0">กำหนดกลุ่มไซส์ให้ SKU</h3>
      <p class="small muted">
        Bplus mirror ไม่มีฟิลด์ไซส์ที่ยืนยันแล้ว ผู้ดูแลจึงกำหนดกลุ่มให้รหัสสินค้าใน CRM ได้ กลุ่มนี้ใช้กับรายงานเท่านั้นและไม่เขียนกลับ ERP
      </p>
      <form class="head-filter" style="margin-bottom: 12px; flex-wrap: wrap" @submit.prevent="saveSizeSegment">
        <div style="min-width: 260px">
          <label class="small muted" style="display: block">ค้นหา SKU / ชื่อสินค้า</label>
          <input v-model="productSearch" placeholder="พิมพ์รหัสหรือชื่อสินค้าเพื่อค้นหา" />
        </div>
        <div style="min-width: 260px">
          <label class="small muted" style="display: block">สินค้า ERP ({{ sizeProducts?.length || 0 }} รายการ)</label>
          <select v-model="sizeForm.erp_product_code" required>
            <option value="">เลือกสินค้า</option>
            <option v-for="p in sizeProducts || []" :key="p.erp_product_id" :value="p.erp_product_code">
              {{ p.erp_product_code }} · {{ p.product_name }}
            </option>
          </select>
        </div>
        <div>
          <label class="small muted" style="display: block">รหัสกลุ่มไซส์</label
          ><input v-model="sizeForm.size_code" required maxlength="40" placeholder="เช่น SIZE-300" />
        </div>
        <div>
          <label class="small muted" style="display: block">ชื่อกลุ่มที่แสดง</label
          ><input v-model="sizeForm.size_label" required maxlength="80" placeholder="เช่น ขนาด 300 กรัม" />
        </div>
        <button type="submit" class="btn primary" :disabled="savingSize">บันทึกกลุ่มไซส์</button>
      </form>
      <div v-if="sizeNotice" class="small" role="status" style="margin-bottom: 8px">{{ sizeNotice }}</div>
      <div class="table-wrap" style="max-height: 240px; overflow: auto">
        <table class="table">
          <thead>
            <tr>
              <th>SKU</th>
              <th>สินค้า</th>
              <th>กลุ่มไซส์</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="p in mappedProducts" :key="p.segment_id">
              <td>{{ p.erp_product_code }}</td>
              <td>{{ p.product_name }}</td>
              <td>{{ p.size_label }} ({{ p.size_code }})</td>
              <td><button type="button" class="btn danger" @click="removeSizeSegment(p)">เอาออก</button></td>
            </tr>
            <tr v-if="!mappedProducts.length">
              <td colspan="4" class="placeholder">ยังไม่ได้จัดกลุ่มไซส์ให้ SKU</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <SkeletonBlock v-if="isLoading" variant="kpis" />
    <template v-else>
      <div class="card panel-pad" style="margin-bottom: 16px">
        <h3 style="margin-top: 0">สรุปตัวเลขเทียบยอด Bplus (ก่อน VAT / VAT / รวม)</h3>
        <div v-if="recon?.summary" class="kpis" style="margin-bottom: 0">
          <div class="card kpi">
            <div class="kpi-label">ยอดขายสุทธิก่อน VAT</div>
            <div class="kpi-value">{{ fmt(recon.summary.net_sales_before_vat) }} ฿</div>
          </div>
          <div class="card kpi">
            <div class="kpi-label">VAT</div>
            <div class="kpi-value">{{ fmt(recon.summary.vat_amount) }} ฿</div>
          </div>
          <div class="card kpi">
            <div class="kpi-label">ลดหนี้ (Doc 308)</div>
            <div class="kpi-value">{{ fmt(recon.summary.return_308_before_vat) }} ฿</div>
          </div>
          <div class="card kpi">
            <div class="kpi-label">ใบจอง (Doc 207 แยกจากขายจริง)</div>
            <div class="kpi-value">{{ fmt(recon.summary.reservation_207_before_vat) }} ฿</div>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="section-head" style="padding-bottom: 12px">
          <h3>รายงานการเข้าพบภาคสนาม 6 ข้อ ({{ fieldReport?.summary?.total_visits || 0 }} รายการ)</h3>
        </div>
        <div class="table-wrap desktop-table-only">
          <table class="table">
            <thead>
              <tr>
                <th>วันที่</th>
                <th>ร้านค้า</th>
                <th>พนักงาน</th>
                <th>ผล</th>
                <th>Q1 แหล่งซื้อ</th>
                <th>Q2 สินค้า</th>
                <th>รูป</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in (fieldReport?.rows || []).slice(0, 50)" :key="r.id">
                <td>{{ new Date(r.visited_at).toLocaleDateString('th-TH') }}</td>
                <td>
                  <b>{{ r.shop_name }}</b>
                </td>
                <td>{{ r.staff_name }}</td>
                <td>
                  <span class="tag blue">{{ r.result }}</span>
                </td>
                <td>{{ r.supplier_name || '—' }}</td>
                <td>{{ r.product_types || '—' }}</td>
                <td>{{ r.photo_count }}</td>
              </tr>
              <tr v-if="!(fieldReport?.rows || []).length">
                <td colspan="7" class="placeholder">ยังไม่มีข้อมูลเข้าพบในช่วงเวลาที่เลือก</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="mob-cards panel-pad">
          <div v-for="r in (fieldReport?.rows || []).slice(0, 50)" :key="`fr-${r.id}`" class="card mob-card">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px">
              <strong>{{ r.shop_name }}</strong>
              <span class="tag blue">{{ r.result }}</span>
            </div>
            <div class="small muted" style="margin-top: 4px">
              {{ new Date(r.visited_at).toLocaleDateString('th-TH') }} · {{ r.staff_name }} · รูป {{ r.photo_count }} ภาพ
            </div>
            <div v-if="r.supplier_name || r.product_types" class="small" style="margin-top: 6px">
              แหล่งซื้อ: {{ r.supplier_name || '—' }} · สินค้า: {{ r.product_types || '—' }}
            </div>
          </div>
          <div v-if="!(fieldReport?.rows || []).length" class="placeholder">ยังไม่มีข้อมูลเข้าพบในช่วงเวลาที่เลือก</div>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import PageHeader from '../../../shared/components/PageHeader.vue';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import VisitPresentationPanel from '../components/VisitPresentationPanel.vue';
import DateRangePicker from '../components/DateRangePicker.vue';
import { crmGet, crmMutate, fmt, isManager } from '../composables/useCrmSession.js';

const isoDate = (d) =>
  `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const now = new Date();
const from = ref(isoDate(new Date(now.getFullYear(), now.getMonth(), 1)));
const to = ref(isoDate(now));
const routeCode = ref('');
const salespersonCode = ref('');
const sizeCode = ref('');
const period = ref('day');
const summaryTab = ref('route');
const customerSearch = ref('');
const productSearch = ref('');
const page = ref(1);
const sizeForm = ref({ erp_product_code: '', size_code: '', size_label: '' });
const savingSize = ref(false);
const sizeNotice = ref('');

const { data: dimensions, refetch: refetchDimensions } = useQuery({
  queryKey: ['crm', 'sales-dimensions', 'BPLUS'],
  queryFn: ({ signal }) => crmGet('/reports/sales-dimensions?source_system=BPLUS', { signal }),
});

const rangeDays = computed(() =>
  from.value && to.value
    ? (Date.parse(`${to.value}T00:00:00Z`) - Date.parse(`${from.value}T00:00:00Z`)) / 86400000 + 1
    : 0
);
const matrixRangeValid = computed(() => rangeDays.value > 0 && (period.value !== 'day' || rangeDays.value <= 31));
const matrixUrl = computed(
  () =>
    `/reports/customer-sales-matrix${qs({
      source_system: 'BPLUS',
      route_code: routeCode.value,
      salesperson_code: salespersonCode.value,
      period: period.value,
      q: customerSearch.value,
      page: page.value,
      per_page: 200,
    })}`
);
const {
  data: matrix,
  isLoading: matrixLoading,
  isFetching: matrixFetching,
  isError: matrixError,
  error: matrixErrorMessage,
} = useQuery({
  queryKey: computed(() => [
    'crm',
    'customer-sales-matrix',
    from.value,
    to.value,
    routeCode.value,
    salespersonCode.value,
    period.value,
    customerSearch.value,
    page.value,
  ]),
  queryFn: ({ signal }) => crmGet(matrixUrl.value, { signal }),
  enabled: matrixRangeValid,
  placeholderData: (prev) => prev,
});

function toggleRouteFilter(code) {
  routeCode.value = routeCode.value === code ? '' : code;
}

function toggleSalespersonFilter(code) {
  salespersonCode.value = salespersonCode.value === code ? '' : code;
}

function clearMatrixFilters() {
  routeCode.value = '';
  salespersonCode.value = '';
  customerSearch.value = '';
}

const { data: sizeProducts, refetch: refetchSizeProducts } = useQuery({
  queryKey: computed(() => ['crm', 'product-size-segments', 'BPLUS', productSearch.value]),
  queryFn: ({ signal }) =>
    crmGet(
      `/reports/product-size-segments${productSearch.value ? `?source_system=BPLUS&q=${encodeURIComponent(productSearch.value)}` : '?source_system=BPLUS'}`,
      { signal }
    ),
  enabled: false,
});

const mappedProducts = computed(() => (sizeProducts.value || []).filter((p) => p.segment_id));
const matrixRows = computed(() => {
  const rows = matrix.value?.data || [];
  const grouped = [];
  let currentRoute = null;
  for (const row of rows) {
    const code = row.route_code || '';
    if (code !== currentRoute) {
      const members = rows.filter((candidate) => (candidate.route_code || '') === code);
      grouped.push({
        type: 'route',
        key: `route-${code || 'unassigned'}`,
        routeCode: code,
        routeName: row.route_name,
        customerCount: members.length,
        net: members.reduce((sum, customer) => sum + Number(customer.net_purchase_before_vat || 0), 0),
      });
      currentRoute = code;
    }
    grouped.push({ ...row, type: 'customer', key: `customer-${row.customer_id}` });
  }
  return grouped;
});

watch([from, to, routeCode, salespersonCode, period, customerSearch], () => {
  page.value = 1;
});

function dayLabel(value) {
  return value.length === 7
    ? new Date(`${value}-01T00:00:00`).toLocaleDateString('th-TH', { month: 'short', year: '2-digit' })
    : new Date(`${value}T00:00:00`).toLocaleDateString('th-TH', { day: '2-digit', month: '2-digit' });
}

function dayKey(value) {
  return value.replaceAll('-', '');
}

async function saveSizeSegment() {
  savingSize.value = true;
  sizeNotice.value = '';
  try {
    await crmMutate('/reports/product-size-segments', 'POST', { source_system: 'BPLUS', ...sizeForm.value });
    sizeNotice.value = 'บันทึกกลุ่มสินค้าแล้ว';
    await Promise.all([refetchSizeProducts(), refetchDimensions()]);
    sizeCode.value = sizeForm.value.size_code.toUpperCase();
  } catch (error) {
    sizeNotice.value = error?.message || 'บันทึกกลุ่มสินค้าไม่สำเร็จ';
  } finally {
    savingSize.value = false;
  }
}

async function removeSizeSegment(product) {
  try {
    await crmMutate(`/reports/product-size-segments/${product.segment_id}`, 'DELETE');
    await Promise.all([refetchSizeProducts(), refetchDimensions()]);
    if (sizeCode.value === product.size_code) sizeCode.value = '';
  } catch (error) {
    sizeNotice.value = error?.message || 'นำกลุ่มไซส์ออกไม่สำเร็จ';
  }
}

function qs(extra = {}) {
  const p = new URLSearchParams();
  if (from.value) p.set('from', from.value);
  if (to.value) p.set('to', to.value);
  for (const [k, v] of Object.entries(extra)) p.set(k, v);
  const s = p.toString();
  return s ? `?${s}` : '';
}

const reconUrl = (fmtType) => `/api/crm/reports/reconciliation${qs({ format: fmtType })}`;
const fieldUrl = (fmtType) => `/api/crm/reports/field-visits${qs({ format: fmtType })}`;

const { data: recon, isLoading: l1 } = useQuery({
  queryKey: computed(() => ['crm', 'recon', from.value, to.value]),
  queryFn: ({ signal }) => crmGet(`/reports/reconciliation${qs({ format: 'json' })}`, { signal }),
});

const { data: fieldReport, isLoading: l2 } = useQuery({
  queryKey: computed(() => ['crm', 'field-report', from.value, to.value]),
  queryFn: ({ signal }) => crmGet(`/reports/field-visits${qs({ format: 'json' })}`, { signal }),
});

const isLoading = computed(() => l1.value && l2.value);
</script>

<style scoped>
.matrix-summary-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
  padding: 10px 12px;
  margin-bottom: 10px;
  border: 1px solid var(--border);
  border-radius: 12px;
  background: #f8fafd;
}

.matrix-summary-stats {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.matrix-summary-tabs {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.matrix-summary-tabs .btn {
  padding: 6px 11px;
  min-height: 34px;
  font-size: 13px;
}

.matrix-breakdown-table th,
.matrix-breakdown-table td {
  padding: 7px 10px;
}

.breakdown-row.clickable {
  cursor: pointer;
}

.breakdown-row.clickable:hover td {
  background: #eff6ff;
}

.breakdown-row.selected td {
  background: #dbeafe;
}
</style>
