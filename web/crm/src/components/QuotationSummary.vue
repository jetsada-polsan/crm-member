<template>
  <div class="qsum">
    <div v-if="form.items.length" class="qsum-lines">
      <div v-for="it in form.items" :key="it.key" class="qsum-line">
        <div class="qsum-line-top">
          <div class="qsum-line-name">
            <b>{{ it.product_name }}</b>
            <small
              >{{ it.unit }} · ฿{{ money(it.unit_price) }}/{{ it.unit
              }}<template v-if="Number(it.line_discount)"> · ลด ฿{{ money(it.line_discount) }}</template></small
            >
          </div>
          <b class="qsum-line-amt">฿{{ money(draft.lineAmount(it)) }}</b>
        </div>
        <div class="qsum-line-bottom">
          <QuotationQtyStepper v-model:qty="it.qty" :label="it.product_name" @remove="draft.removeLine(it)" />
          <button type="button" class="qsum-link" :aria-expanded="it.showPrice" @click="it.showPrice = !it.showPrice">
            {{ it.showPrice ? 'ซ่อน' : 'แก้ราคา / ส่วนลด' }}
          </button>
        </div>
        <div v-if="it.showPrice" class="qsum-two">
          <label class="qsum-field">
            ราคาต่อหน่วย (บาท)
            <input
              :id="`${idPrefix}-price-${it.key}`"
              v-model.number="it.unit_price"
              class="input"
              type="number"
              min="0"
              step="any"
              inputmode="decimal"
              @focus="$event.target.select()"
            />
          </label>
          <label class="qsum-field">
            ส่วนลดรายการนี้ (บาท)
            <input
              :id="`${idPrefix}-disc-${it.key}`"
              v-model.number="it.line_discount"
              class="input"
              type="number"
              min="0"
              step="any"
              inputmode="decimal"
              @focus="$event.target.select()"
            />
          </label>
        </div>
      </div>
    </div>
    <div v-else class="qsum-hint">ยังไม่มีสินค้า เลือกจากช่องค้นหาสินค้า</div>

    <template v-if="form.items.length">
      <div v-if="extrasOpen" class="qsum-extras">
        <div class="qsum-two">
          <label class="qsum-field">
            ส่วนลดท้ายบิล (บาท)
            <input
              :id="`${idPrefix}-discount`"
              v-model.number="form.discount"
              class="input"
              type="number"
              min="0"
              step="any"
              inputmode="decimal"
              @focus="$event.target.select()"
            />
          </label>
          <label class="qsum-field">
            ยืนราคา (วัน)
            <input
              :id="`${idPrefix}-valid`"
              v-model.number="form.valid_days"
              class="input"
              type="number"
              min="1"
              max="90"
              step="1"
              inputmode="numeric"
              @focus="$event.target.select()"
            />
          </label>
        </div>
        <label class="qsum-field">
          หมายเหตุถึงลูกค้า
          <textarea
            :id="`${idPrefix}-note`"
            v-model="form.note"
            class="input"
            rows="2"
            maxlength="1000"
            placeholder="เช่น ส่งฟรีในเขตเมือง ชำระเงินสดเมื่อรับของ"
          />
        </label>
      </div>
      <button v-else type="button" class="qsum-link" @click="showExtras = true">
        + ส่วนลดท้ายบิล / หมายเหตุ / วันยืนราคา
      </button>
    </template>

    <dl class="qsum-sums">
      <div>
        <dt>รวม {{ form.items.length }} รายการ</dt>
        <dd>฿{{ money(draft.subtotal.value) }}</dd>
      </div>
      <div v-if="Number(form.discount)">
        <dt>ส่วนลดท้ายบิล</dt>
        <dd>−฿{{ money(form.discount) }}</dd>
      </div>
      <div class="qsum-total">
        <dt>ยอดสุทธิ (รวม VAT)</dt>
        <dd>฿{{ money(draft.grandTotal.value) }}</dd>
      </div>
    </dl>

    <button
      type="button"
      class="btn primary qsum-save"
      :disabled="draft.saving.value || !draft.canSave.value"
      @click="draft.save"
    >
      {{ draft.saving.value ? 'กำลังบันทึก…' : draft.canSave.value ? 'บันทึกใบเสนอราคา' : draft.saveLabel.value }}
    </button>
  </div>
</template>

<script setup>
import { computed, inject, ref } from 'vue';
import QuotationQtyStepper from './QuotationQtyStepper.vue';
import { money } from '../composables/useCrmSession.js';

defineProps({
  /** Keeps field ids unique when the summary is shown both in the side panel and the phone sheet. */
  idPrefix: { type: String, default: 'qsum' },
});

/** Shared draft state provided by QuotationsView. */
const draft = inject('quotationDraft');
const form = computed(() => draft.form.value);
const showExtras = ref(false);
const extrasOpen = computed(() => showExtras.value || Number(form.value.discount) > 0 || Boolean(form.value.note));
</script>

<style scoped>
.qsum {
  display: grid;
  gap: 12px;
}
.qsum-lines {
  display: grid;
  gap: 8px;
}
.qsum-line {
  border: 1px solid var(--border);
  border-radius: 12px;
  padding: 10px 12px;
  display: grid;
  gap: 8px;
}
.qsum-line-top {
  display: flex;
  justify-content: space-between;
  gap: 10px;
}
.qsum-line-name {
  display: grid;
  gap: 2px;
  min-width: 0;
}
.qsum-line-name b {
  font-size: 14.5px;
  overflow-wrap: anywhere;
}
.qsum-line-name small {
  color: var(--muted);
  font-size: 12.5px;
}
.qsum-line-amt {
  font-size: 15px;
  white-space: nowrap;
}
.qsum-line-bottom {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
}
.qsum-link {
  border: 0;
  background: none;
  color: var(--blue);
  font: inherit;
  font-size: 13.5px;
  font-weight: 600;
  cursor: pointer;
  padding: 8px 0;
  min-height: 40px;
  text-align: left;
  justify-self: start;
}
.qsum-two {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}
.qsum-extras {
  display: grid;
  gap: 8px;
}
.qsum-field {
  display: grid;
  gap: 4px;
  font-size: 12.5px;
  color: var(--muted);
}
.qsum-field .input {
  font-size: 16px;
  min-height: 44px;
  width: 100%;
}
.qsum-hint {
  color: var(--muted);
  font-size: 13.5px;
  text-align: center;
  padding: 12px 8px;
}
.qsum-sums {
  display: grid;
  gap: 4px;
  margin: 0;
  padding-top: 10px;
  border-top: 1px dashed var(--border);
}
.qsum-sums > div {
  display: flex;
  justify-content: space-between;
  gap: 10px;
  font-size: 14px;
}
.qsum-sums dt {
  color: var(--muted);
}
.qsum-sums dd {
  margin: 0;
  font-weight: 600;
}
.qsum-total dt {
  color: var(--ink) !important;
  font-weight: 700;
  font-size: 15px;
}
.qsum-total dd {
  font-size: 22px;
  font-weight: 800 !important;
}
.qsum-save {
  width: 100%;
  min-height: 50px;
  font-size: 16px;
}
</style>
