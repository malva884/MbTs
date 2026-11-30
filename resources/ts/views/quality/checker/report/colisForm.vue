<script setup lang="ts">
import InvoiceProductEdit from './InvoiceProductEdit.vue'

export interface editedItem {
  id: string
  ol?: string
  coils: Coils[]
}

interface Props {
  data: editedItem
  tipo: number
}

export interface Coils {
  coil: string
  fo_try: number
}

const props = defineProps<Props>()

const emit = defineEmits<{
  (e: 'push', value: Coils): void
  (e: 'remove', id: number): void
}>()

// 👉 Add item function
const addItem = () => {
  emit('push', {
    coil_t: '',
    fo_try: null,
  })
}

// 👉 Remove Product edit section
const removeProduct = (id: number) => {
  emit('remove', id)
}
</script>

<template>
  <VCard
    flat
    border
  >
    <VCardText class="pa-4">
      <div class="d-flex align-center justify-space-between mb-3">
        <span class="text-sm font-weight-medium">
          {{ $t('Label.Bobine') }}
        </span>
        <VBtn
          v-if="!props.data.id"
          size="small"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-plus"
          @click="addItem"
        >
          {{ $t('Label.Bobina') }}
        </VBtn>
      </div>

      <!-- 👉 Add purchased products -->
      <div
        v-for="(col, index) in props.data.coils"
        :key="index"
        class="mb-2"
      >
        <InvoiceProductEdit
          :id="index"
          :tipo="props.tipo"
          :data="col"
          :ol="props.data.ol"
          @remove-product="removeProduct"
        />
      </div>
    </VCardText>
  </VCard>
</template>
