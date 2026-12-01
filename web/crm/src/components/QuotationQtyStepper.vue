<template>
  <div :class="['qs', { small }]">
    <button type="button" :aria-label="qty <= 1 ? `เอา ${label} ออก` : 'ลดจำนวน'" @click="decrease">
      {{ qty <= 1 ? '🗑' : '−' }}
    </button>
    <input
      type="number"
      min="1"
      step="1"
      inputmode="numeric"
      :aria-label="`จำนวน ${label}`"
      :value="qty"
      @input="onInput"
      @blur="onBlur"
      @focus="$event.target.select()"
    />
    <button type="button" aria-label="เพิ่มจำนวน" @click="emit('update:qty', (Number(qty) || 0) + 1)">+</button>
  </div>
</template>

<script setup>
const props = defineProps({
  qty: { type: [Number, String], required: true },
  label: { type: String, default: '' },
  small: { type: Boolean, default: false },
});
const emit = defineEmits(['update:qty', 'remove']);

function decrease() {
  const next = (Number(props.qty) || 1) - 1;
  if (next < 1) emit('remove');
  else emit('update:qty', next);
}

/** Lets the field be empty while typing; a bad value snaps back to 1 when the field loses focus. */
function onInput(e) {
  emit('update:qty', e.target.value === '' ? '' : Number(e.target.value));
}
function onBlur() {
  if (!(Number(props.qty) > 0)) emit('update:qty', 1);
}
</script>

<style scoped>
.qs {
  display: inline-flex;
  align-items: center;
  border: 1px solid var(--border);
  border-radius: 10px;
  overflow: hidden;
  background: #fff;
  flex: none;
}
.qs button {
  width: 44px;
  height: 44px;
  border: 0;
  background: #f1f5f9;
  font-size: 20px;
  cursor: pointer;
  color: var(--ink);
}
.qs button:active {
  background: #e2e8f0;
}
.qs input {
  width: 54px;
  height: 44px;
  border: 0;
  text-align: center;
  font: inherit;
  font-size: 16px;
  font-weight: 700;
  background: transparent;
  color: inherit;
  -moz-appearance: textfield;
  appearance: textfield;
}
.qs input::-webkit-outer-spin-button,
.qs input::-webkit-inner-spin-button {
  -webkit-appearance: none;
  margin: 0;
}
.qs.small button {
  width: 40px;
  height: 40px;
}
.qs.small input {
  width: 46px;
  height: 40px;
}
</style>
