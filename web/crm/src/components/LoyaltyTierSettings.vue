<template>
  <div class="card lts">
    <div class="section-head">
      <div>
        <h3>ระดับลูกค้า เพดานแต้ม และอายุแต้ม</h3>
        <small>ระดับคิดจากยอดซื้อก่อน VAT ย้อนหลัง 90 วัน · เพดานนับตามเดือนที่ขาย</small>
      </div>
    </div>

    <div v-if="activeRule" class="lts-rule">
      <label>
        เพดานแต้ม/เดือน (ร้านที่ยังไม่มีระดับ)
        <input id="lts-rule-cap" v-model.number="ruleForm.monthly_point_cap" class="input" type="number" min="1" placeholder="ไม่จำกัด" />
      </label>
      <label>
        แต้มหมดอายุหลัง (เดือน)
        <input id="lts-rule-expire" v-model.number="ruleForm.points_expire_months" class="input" type="number" min="1" max="120" placeholder="ไม่หมดอายุ" />
      </label>
      <button type="button" class="btn primary" :disabled="saving" @click="saveRule">บันทึก</button>
    </div>
    <div v-else class="lts-empty">ยังไม่มีกติกาที่เปิดใช้งาน</div>

    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>ระดับ</th>
            <th>ยอด 90 วันขั้นต่ำ (บาท)</th>
            <th>เพดานแต้ม/เดือน</th>
            <th>เปิดใช้</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="t in tierRows" :key="t.id">
            <td><input :id="`lts-name-${t.id}`" v-model="t.name" class="input" /></td>
            <td><input :id="`lts-spend-${t.id}`" v-model.number="t.min_spend_3m" class="input" type="number" min="0" /></td>
            <td><input :id="`lts-cap-${t.id}`" v-model.number="t.monthly_point_cap" class="input" type="number" min="1" placeholder="ไม่จำกัด" /></td>
            <td><input :id="`lts-active-${t.id}`" v-model="t.is_active" type="checkbox" /></td>
            <td><button type="button" class="btn sm" :disabled="saving" @click="saveTier(t)">บันทึก</button></td>
          </tr>
        </tbody>
      </table>
    </div>
    <small class="lts-note">ค่าใหม่ใช้กับบิลที่ sync เข้ามาหลังบันทึก เดือนที่มีบิลใหม่จะถูกคำนวณเพดานใหม่ทั้งเดือน</small>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import { toast } from '../../../shared/composables/useUiStore.js';
import { crmGet, crmMutate } from '../composables/useCrmSession.js';

const props = defineProps({ rules: { type: Array, default: () => [] } });
const emit = defineEmits(['saved']);
const saving = ref(false);

const activeRule = computed(() => props.rules.find((r) => r.is_active) || null);
const ruleForm = ref({ monthly_point_cap: null, points_expire_months: null });
watch(
  activeRule,
  (r) => {
    ruleForm.value = { monthly_point_cap: r?.monthly_point_cap ?? null, points_expire_months: r?.points_expire_months ?? null };
  },
  { immediate: true },
);

const { data: tiers, refetch } = useQuery({
  queryKey: ['crm', 'loyalty-tiers'],
  queryFn: ({ signal }) => crmGet('/loyalty/tiers', { signal }),
});
const tierRows = ref([]);
watch(
  tiers,
  (list) => {
    tierRows.value = (list || []).map((t) => ({ ...t, min_spend_3m: Number(t.min_spend_3m), is_active: !!t.is_active }));
  },
  { immediate: true },
);

const blankToNull = (v) => (v === '' || v === null || v === undefined ? null : Number(v));

async function saveRule() {
  saving.value = true;
  try {
    await crmMutate(`/loyalty/rules/${activeRule.value.id}`, 'PATCH', {
      monthly_point_cap: blankToNull(ruleForm.value.monthly_point_cap),
      points_expire_months: blankToNull(ruleForm.value.points_expire_months),
    });
    toast.success('บันทึกเพดานและอายุแต้มแล้ว');
    emit('saved');
  } catch (e) {
    toast.error('บันทึกไม่สำเร็จ', e);
  } finally {
    saving.value = false;
  }
}

async function saveTier(t) {
  saving.value = true;
  try {
    await crmMutate(`/loyalty/tiers/${t.id}`, 'PATCH', {
      name: t.name,
      min_spend_3m: Number(t.min_spend_3m) || 0,
      monthly_point_cap: blankToNull(t.monthly_point_cap),
      is_active: !!t.is_active,
    });
    toast.success(`บันทึกระดับ ${t.name} แล้ว`);
    refetch();
  } catch (e) {
    toast.error('บันทึกไม่สำเร็จ', e);
  } finally {
    saving.value = false;
  }
}
</script>

<style scoped>
.lts { padding: 16px 18px; display: grid; gap: 14px; margin-bottom: 16px; }
.lts-rule { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
.lts-rule label { display: grid; gap: 4px; font-size: 13px; color: var(--muted, #64748b); min-width: 200px; }
.lts-empty, .lts-note { color: var(--muted, #64748b); font-size: 12px; }
.lts .table .input { min-width: 90px; }
</style>
