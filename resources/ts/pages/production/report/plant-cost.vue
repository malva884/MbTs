<script setup lang="ts">
import { useI18n } from 'vue-i18n'

definePage({
  meta: {
    action: 'create',
    subject: 'Produzione-Report',
  },
})

const { t } = useI18n()

const date = new Date()
const years = ref<number[]>([date.getFullYear(), date.getFullYear() - 1, date.getFullYear() - 2])
const year = ref(date.getFullYear())
const month = ref(date.getMonth() + 1)
const months = [
  { title: 'Gennaio', value: 1 }, { title: 'Febbraio', value: 2 }, { title: 'Marzo', value: 3 },
  { title: 'Aprile', value: 4 }, { title: 'Maggio', value: 5 }, { title: 'Giugno', value: 6 },
  { title: 'Luglio', value: 7 }, { title: 'Agosto', value: 8 }, { title: 'Settembre', value: 9 },
  { title: 'Ottobre', value: 10 }, { title: 'Novembre', value: 11 }, { title: 'Dicembre', value: 12 },
]

interface CostRow {
  id: number
  column: string
  title: string
  value: number | null
  readonly: boolean
  total: boolean
  gp: boolean
  type_value: string
}

const rowsOf = ref<CostRow[]>([])
const rowsCc = ref<CostRow[]>([])
const loading = ref(false)
const savingColumn = ref<string | null>(null)
const recalcLoading = ref(false)
const snackbar = ref({ show: false, message: '', color: 'success' })

const userData = useCookie<any>('userData')
const isSuperAdmin = computed(() => String(userData.value?.role || '').toLowerCase() === 'super admin')


const periodo = computed(() => `${year.value}-${String(month.value).padStart(2, '0')}`)

const notify = (message: string, color = 'success') => {
  snackbar.value = { show: true, message, color }
}

const loadRows = async (type: 'of' | 'cc') => {
  const { data } = await useApi<CostRow[]>(createUrl('/production/plant/plant-cost', {
    query: { periodo: periodo.value, type },
  }))

  return (data.value || []).map((r: CostRow) => ({
    ...r,
    value: r.value === null || r.value === undefined ? null : Math.round(Number(r.value) * 100) / 100,
  }))
}

const loadData = async () => {
  loading.value = true
  try {
    const [of, cc] = await Promise.all([loadRows('of'), loadRows('cc')])
    rowsOf.value = of
    rowsCc.value = cc
  }
  finally {
    loading.value = false
  }
}

const saveCell = async (row: CostRow, type: 'of' | 'cc') => {
  if (row.readonly || row.value === null || row.value === undefined || row.value === '')
    return

  savingColumn.value = row.column
  try {
    const { data } = await useApi<any>('/production/plant/plant-cost').post({
      id: row.id,
      column: row.column,
      value: row.value,
    }).json()

    if (data.value?.success) {
      // ricarica la griglia per riflettere i ricalcoli (totale, costo/ckm, ckm/employee)
      if (type === 'of')
        rowsOf.value = await loadRows('of')
      else
        rowsCc.value = await loadRows('cc')

      notify(t('Label.Salvato') || 'Salvato')
    }
    else {
      notify(data.value?.message || 'Errore salvataggio', 'error')
    }
  }
  finally {
    savingColumn.value = null
  }
}

const recalcKg = async () => {
  recalcLoading.value = true
  try {
    const { data } = await useApi<any>('/production/plant/plant-cost/recalc-kg').post({
      periodo: periodo.value,
    }).json()

    if (data.value?.success) {
      rowsCc.value = await loadRows('cc')
      notify('Kg ricalcolati dai movimenti di magazzino')
    }
    else {
      notify(data.value?.message || 'Errore ricalcolo', 'error')
    }
  }
  finally {
    recalcLoading.value = false
  }
}

const formatValue = (row: CostRow) => {
  const v = row.value
  if (v === null || v === undefined)
    return '0'

  switch (row.type_value) {
    case '€':
      return new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format(Number(v))
    case '%':
      return `${v} %`
    case 'km':
      return `${v} Km`
    case 'kg':
      return `${v} Kg`
    case 'KfKm':
      return `${v} KfKm`
    case 'Kwh':
      return `${v} Kwh`
    case 'Smc':
      return `${v} Smc`
    default:
      return String(v)
  }
}

const rowValue = (rows: CostRow[], col: string) =>
  rows.find(r => r.column === col)?.value ?? 0

const summary = computed(() => ({
  ofTotal: rowValue(rowsOf.value, 'of_total'),
  ofCkmCost: rowValue(rowsOf.value, 'of_ckm_cost'),
  ccTotal: rowValue(rowsCc.value, 'cc_total'),
  ccCkmCost: rowValue(rowsCc.value, 'cc_ckm_cost'),
}))

const euro = (v: number) =>
  new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format(v || 0)

const monthName = computed(() => months.find(m => m.value === month.value)?.title || '')

onMounted(loadData)
</script>

<template>
  <div>
    <!-- Header: titolo + periodo -->
    <VCard class="mb-5 plant-cost-hero">
      <VCardText class="d-flex flex-wrap align-center gap-4 pa-5">
        <VAvatar color="primary" variant="tonal" rounded size="44">
          <VIcon icon="tabler-building-factory-2" size="26" />
        </VAvatar>
        <div>
          <div class="text-h6 font-weight-bold">Costi di Plant</div>
          <div class="text-caption text-medium-emphasis">
            Inserimento costi mensili · produzione sincronizzata da GP
          </div>
        </div>
        <VSpacer />
        <div class="d-flex align-center gap-3">
          <VChip
            color="primary"
            variant="elevated"
            size="small"
            prepend-icon="tabler-calendar-month"
          >
            {{ monthName }} {{ year }}
          </VChip>
          <VSelect
            v-model="month"
            :items="months"
            :label="$t('Label.Mese') || 'Mese'"
            density="compact"
            hide-details
            style="inline-size: 150px"
            :disabled="loading"
            @update:model-value="loadData"
          />
          <VSelect
            v-model="year"
            :items="years"
            :label="$t('Label.Anno') || 'Anno'"
            density="compact"
            hide-details
            style="inline-size: 110px"
            :disabled="loading"
            @update:model-value="loadData"
          />
        </div>
      </VCardText>
      <VProgressLinear v-if="loading" indeterminate color="primary" />

      <!-- Riepilogo totali -->
      <VCardText v-if="!loading" class="pt-0 pb-5 px-5">
        <VRow dense>
          <VCol cols="6" md="3">
            <div class="summary-chip summary-of">
              <span class="d-flex align-center">
                <VIcon icon="tabler-circle-dot" size="16" class="me-1" />
                <span class="text-caption">Totale Ottico</span>
              </span>
              <span class="font-weight-bold">{{ euro(summary.ofTotal) }}</span>
            </div>
          </VCol>
          <VCol cols="6" md="3">
            <div class="summary-chip summary-of">
              <span class="d-flex align-center">
                <VIcon icon="tabler-arrows-exchange-2" size="16" class="me-1" />
                <span class="text-caption">€ / Ckm Ottico</span>
              </span>
              <span class="font-weight-bold">{{ euro(summary.ofCkmCost) }}</span>
            </div>
          </VCol>
          <VCol cols="6" md="3">
            <div class="summary-chip summary-cc">
              <span class="d-flex align-center">
                <VIcon icon="tabler-coin" size="16" class="me-1" />
                <span class="text-caption">Totale Rame</span>
              </span>
              <span class="font-weight-bold">{{ euro(summary.ccTotal) }}</span>
            </div>
          </VCol>
          <VCol cols="6" md="3">
            <div class="summary-chip summary-cc">
              <span class="d-flex align-center">
                <VIcon icon="tabler-arrows-exchange-2" size="16" class="me-1" />
                <span class="text-caption">€ / Ckm Rame</span>
              </span>
              <span class="font-weight-bold">{{ euro(summary.ccCkmCost) }}</span>
            </div>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <VRow>
      <!-- Costi per Ottico -->
      <VCol cols="12" md="6">
        <VCard>
          <div class="card-head card-head-of">
            <VIcon icon="tabler-circle-dot" size="20" class="me-2" />
            <span class="text-subtitle-1 font-weight-bold">Costi per Ottico</span>
            <VSpacer />
            <VChip size="x-small" variant="tonal" color="info">
              {{ rowsOf.filter(r => !r.readonly).length }} campi editabili
            </VChip>
          </div>

          <VTable density="compact" class="cost-table">
            <tbody>
              <tr
                v-for="row in rowsOf"
                :key="row.column"
                :class="{ 'row-total': row.total, 'row-gp': row.gp }"
              >
                <td class="title-cell">
                  {{ row.title }}
                  <VTooltip v-if="row.gp" location="top" text="Valore sincronizzato da GP">
                    <template #activator="{ props }">
                      <VChip
                        v-bind="props"
                        size="x-small"
                        color="info"
                        variant="tonal"
                        class="ms-2 gp-chip"
                      >
                        GP
                      </VChip>
                    </template>
                  </VTooltip>
                </td>
                <td class="value-cell">
                  <template v-if="!row.readonly">
                    <VTextField
                      v-model="row.value"
                      type="number"
                      density="compact"
                      variant="plain"
                      hide-details
                      class="right-input"
                      :disabled="savingColumn === row.column"
                      @blur="saveCell(row, 'of')"
                      @keyup.enter="saveCell(row, 'of')"
                    />
                    <VProgressCircular
                      v-if="savingColumn === row.column"
                      indeterminate
                      size="14"
                      width="2"
                      color="primary"
                      class="ms-1"
                    />
                  </template>
                  <span v-else class="readonly-value" :class="{ 'total-value': row.total }">
                    {{ formatValue(row) }}
                  </span>
                </td>
              </tr>
            </tbody>
          </VTable>
        </VCard>
      </VCol>

      <!-- Costi per Rame -->
      <VCol cols="12" md="6">
        <VCard>
          <div class="card-head card-head-cc">
            <VIcon icon="tabler-coin" size="20" class="me-2" />
            <span class="text-subtitle-1 font-weight-bold">Costi per Rame</span>
            <VSpacer />
            <VTooltip v-if="isSuperAdmin" location="top" text="Ricalcola Kg Impiegati dai movimenti di magazzino (classe 2xx, tag RAWWKCC)">
              <template #activator="{ props }">
                <VBtn
                  v-bind="props"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="me-2"
                  prepend-icon="tabler-refresh"
                  :loading="recalcLoading"
                  @click="recalcKg"
                >
                  Ricalcola Kg
                </VBtn>
              </template>
            </VTooltip>
            <VChip size="x-small" variant="tonal" color="warning">
              {{ rowsCc.filter(r => !r.readonly).length }} campi editabili
            </VChip>
          </div>

          <VTable density="compact" class="cost-table">
            <tbody>
              <tr
                v-for="row in rowsCc"
                :key="row.column"
                :class="{ 'row-total': row.total, 'row-gp': row.gp }"
              >
                <td class="title-cell">
                  {{ row.title }}
                  <VTooltip v-if="row.gp" location="top" text="Valore sincronizzato da GP">
                    <template #activator="{ props }">
                      <VChip
                        v-bind="props"
                        size="x-small"
                        color="info"
                        variant="tonal"
                        class="ms-2 gp-chip"
                      >
                        GP
                      </VChip>
                    </template>
                  </VTooltip>
                </td>
                <td class="value-cell">
                  <template v-if="!row.readonly">
                    <VTextField
                      v-model="row.value"
                      type="number"
                      density="compact"
                      variant="plain"
                      hide-details
                      class="right-input"
                      :disabled="savingColumn === row.column"
                      @blur="saveCell(row, 'cc')"
                      @keyup.enter="saveCell(row, 'cc')"
                    />
                    <VProgressCircular
                      v-if="savingColumn === row.column"
                      indeterminate
                      size="14"
                      width="2"
                      color="warning"
                      class="ms-1"
                    />
                  </template>
                  <span v-else class="readonly-value" :class="{ 'total-value': row.total }">
                    {{ formatValue(row) }}
                  </span>
                </td>
              </tr>
            </tbody>
          </VTable>
        </VCard>
      </VCol>
    </VRow>

    <VSnackbar v-model="snackbar.show" :color="snackbar.color" :timeout="2000" location="top end">
      {{ snackbar.message }}
    </VSnackbar>
  </div>
</template>

<style scoped>
.plant-cost-hero {
  border-block-start: 3px solid rgb(var(--v-theme-primary));
}

.card-head {
  display: flex;
  align-items: center;
  padding: 10px 16px;
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.card-head-of {
  background: linear-gradient(90deg, rgba(var(--v-theme-primary), 0.12), transparent);
  color: rgb(var(--v-theme-primary));
}

.card-head-cc {
  background: linear-gradient(90deg, rgba(var(--v-theme-warning), 0.16), transparent);
  color: rgb(var(--v-theme-warning));
}

.summary-chip {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  border-radius: 8px;
  justify-content: space-between;
}

.summary-of {
  background: rgba(var(--v-theme-primary), 0.08);
  color: rgb(var(--v-theme-primary));
}

.summary-cc {
  background: rgba(var(--v-theme-warning), 0.1);
  color: rgb(var(--v-theme-warning));
}

.cost-table :deep(tbody tr) {
  transition: background 0.15s;
}

.cost-table :deep(tbody tr:nth-child(even):not(.row-total)) {
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.cost-table :deep(tbody tr:hover:not(.row-total)) {
  background: rgba(var(--v-theme-primary), 0.06);
}

.row-gp .title-cell {
  font-weight: 600;
}

.title-cell {
  color: rgb(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.82rem;
}

.value-cell {
  text-align: end;
  min-inline-size: 180px;
  padding-block: 2px !important;
}

.right-input :deep(input) {
  text-align: end;
  font-size: 0.85rem;
}

.readonly-value {
  font-variant-numeric: tabular-nums;
  font-size: 0.85rem;
  color: rgb(var(--v-theme-on-surface));
}

.row-total {
  background: rgba(var(--v-theme-warning), 0.14) !important;
  border-block-start: 2px solid rgba(var(--v-theme-warning), 0.4);
}

.row-total .title-cell {
  font-weight: 700;
  color: rgb(var(--v-theme-on-surface));
}

.total-value {
  font-weight: 700;
  font-size: 0.9rem;
}

.gp-chip {
  font-size: 0.6rem;
  block-size: 18px;
}
</style>
