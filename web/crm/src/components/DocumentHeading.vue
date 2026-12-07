<template>
  <header class="document-heading">
    <div v-if="$slots.actions" class="document-toolbar">
      <slot name="actions" />
    </div>
    <div class="document-letterhead">
      <div class="document-brand">
        <img src="/favicon.svg" width="44" height="44" alt="" />
        <strong>POPSTAR Connect</strong>
      </div>
      <div class="document-title">
        <h1>{{ title }}</h1>
        <span lang="en">{{ englishTitle }}</span>
      </div>
    </div>
  </header>
</template>

<script setup>
defineProps({
  title: { type: String, required: true },
  englishTitle: { type: String, required: true },
});
</script>

<style scoped>
.document-heading {
  margin-bottom: 12px;
  border: 1px solid #111827;
  border-radius: 6px;
  background: #fff;
  color: #111827;
  font-family: Sarabun, 'Noto Sans Thai', Tahoma, sans-serif;
}

.document-toolbar {
  display: flex;
  justify-content: center;
  flex-wrap: wrap;
  gap: 8px;
  padding: 9px 12px;
  border-radius: 5px 5px 0 0;
  background: #111827;
}

.document-toolbar :slotted(.btn) {
  min-height: 40px;
  border-radius: 6px;
  font-family: inherit;
}

.document-toolbar :slotted(.btn.primary) {
  background: #0369a1;
  border-color: #0369a1;
  box-shadow: none;
}

.document-letterhead {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px 20px;
  padding: 16px;
}

.document-brand {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 1.12rem;
}

.document-brand img {
  flex: none;
}

.document-title {
  min-width: min(240px, 100%);
  padding: 6px 16px;
  border: 1px solid #111827;
  border-radius: 6px;
  text-align: center;
}

.document-title h1 {
  margin: 0;
  color: inherit;
  font-size: clamp(1.25rem, 3vw, 1.55rem);
  font-weight: 700;
  line-height: 1.35;
}

.document-title span {
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
}

@media (max-width: 620px) {
  .document-letterhead {
    flex-direction: column;
    padding: 12px;
  }

  .document-title {
    align-self: stretch;
  }

  .document-toolbar :slotted(.btn) {
    min-height: 44px;
  }
}
</style>
