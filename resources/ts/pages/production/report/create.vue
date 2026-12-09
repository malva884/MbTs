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

const config = ref<any>({ departments: {}, teams: [], weeks: 4 })
const rows = ref<Record<string, any[]>>({})
const deptRows = ref<any[]>([])
const kmRows = ref<any[]>([])
const loading = ref(false)
const snackbar = ref({ show: false, message: '', color: 'success' })

const periodo = computed(() => `${year.value}-${String(month.value).padStart(2, '0')}`)
const departmentKeys = computed(() => Object.keys(config.value.departments || {}))
const weekCols = computed(() => Array.from({ length: config.value.weeks || 4 }, (_, i) => `week_${i + 1}`))

const notify = (message: string, color = 'success') => {
  snackbar.value = { show: true, message, color }
}

const loadConfig = async () => {
  const { data } = await useApi<any>(createUrl('/production/report/config'))
  if (data.value)
    config.value = data.value
}

const num2 = (v: any) => (v === null || v === undefined || v === '' ? null : Math.round(Number(v) * 100) / 100)

const loadData = async () => {
  loading.value = true
  try {
    const calls = departmentKeys.value.map(ref =>
      useApi<any>(createUrl('/production/report/availability', {
        query: { periodo: periodo.value, operation: ref },
      })))

    const [{ data: depts }, { data: kms }, ...results] = await Promise.all([
      useApi<any>(createUrl('/production/report/departments', { query: { periodo: periodo.value } })),
      useApi<any>(createUrl('/production/report/kms', { query: { periodo: periodo.value } })),
      ...calls,
    ])

    deptRows.value = (depts.value?.objs || []).map((o: any) => ({
      ...o,
      performance_rate: num2(o.performance_rate),
      ftr: num2(o.ftr),
    }))

    kmRows.value = (kms.value?.objs || []).map((o: any) => ({
      ...o,
      target: num2(o.target),
      week_1: num2(o.week_1),
      week_2: num2(o.week_2),
      week_3: num2(o.week_3),
      week_4: num2(o.week_4),
      week_5: num2(o.week_5),
    }))

    departmentKeys.value.forEach((ref, i) => {
      rows.value[ref] = (results[i].data.value?.objs || []).map((o: any) => ({
        ...o,
        week_1: num2(o.week_1),
        week_2: num2(o.week_2),
        week_3: num2(o.week_3),
        week_4: num2(o.week_4),
        week_5: num2(o.week_5),
        av: num2(o.av),
      }))
    })
  }
  finally {
    loading.value = false
  }
}

const saveRow = async (row: any) => {
  const { data } = await useApi<any>(`/production/report/availability/${row.id}`).post({
    week_1: row.week_1, week_2: row.week_2, week_3: row.week_3,
    week_4: row.week_4, week_5: row.week_5,
  }).json()

  if (data.value?.success) {
    row.av = data.value.obj.av
    notify(t('Label.Salvato') || 'Salvato')
  }
  else {
    notify('Errore salvataggio', 'error')
  }
}

const saveDept = async (row: any, field: string) => {
  const { data } = await useApi<any>(`/production/report/departments/${row.id}`).post({
    field,
    value: row[field],
  }).json()

  if (data.value?.success)
    notify(t('Label.Salvato') || 'Salvato')
  else
    notify('Errore salvataggio', 'error')
}

const saveKm = async (row: any, field: string) => {
  const { data } = await useApi<any>(`/production/report/kms/${row.id}`).post({
    field,
    value: row[field],
  }).json()

  if (data.value?.success)
    notify(t('Label.Salvato') || 'Salvato')
  else
    notify('Errore salvataggio', 'error')
}

const deptMap = computed<Record<string, any>>(() => {
  const map: Record<string, any> = {}
  for (const row of deptRows.value)
    map[row.reference] = row

  return map
})

const kmMap = computed<Record<string, any>>(() => {
  const map: Record<string, any> = {}
  for (const row of kmRows.value)
    map[row.metric] = row

  return map
})

onMounted(async () => {
  await loadConfig()
  await loadData()
})
</script>

<template>
  <div>
    <VRow>
      <VCol cols="12">
        <VCard>
          <VCardText class="d-flex flex-wrap py-4 gap-4 align-center">
            <div class="text-h6">Inserimento Dati OEE%</div>
            <VSpacer />
            <VCol cols="6" sm="2">
              <VSelect
                v-model="month"
                :items="months"
                :label="$t('Label.Mese') || 'Mese'"
                density="compact"
                :disabled="loading"
                @update:model-value="loadData"
              />
            </VCol>
            <VCol cols="6" sm="2">
              <VSelect
                v-model="year"
                :items="years"
                :label="$t('Label.Anno') || 'Anno'"
                density="compact"
                :disabled="loading"
                @update:model-value="loadData"
              />
            </VCol>
          </VCardText>
          <VProgressLinear v-if="loading" indeterminate color="primary" />
        </VCard>
      </VCol>
    </VRow>

    <template v-for="ref_ in departmentKeys" :key="ref_">
      <VCard class="mb-4">
        <div class="d-flex align-center py-2 px-3 bg-header border-b">
          <span class="text-subtitle-2 font-weight-bold text-error">{{ config.departments[ref_].label }}</span>
        </div>
        <VCardText class="pa-2">
          <VRow dense>
            <!-- Availability Rate% -->
            <VCol cols="12" md="8">
              <VCard variant="outlined">
                <div class="py-1.5 px-3 bg-header border-b">
                  <span class="text-caption font-weight-bold text-high-emphasis text-error">Availability Rate%</span>
                </div>
                    <VTable density="compact" class="text-no-wrap">
                      <thead>
                        <tr>
                          <th>Machine</th>
                          <th>Team</th>
                          <th v-for="(w, i) in weekCols" :key="w" class="text-center">{{ i + 1 }}° Week</th>
                          <th class="text-center">Avarage</th>
                        </tr>
                      </thead>
                      <tbody>
                        <template
                          v-for="machine in config.departments[ref_].machines"
                          :key="machine"
                        >
                          <tr
                            v-for="(row, idx) in (rows[ref_] || []).filter(r => r.machinery === machine)"
                            :key="row.id"
                          >
                            <td v-if="idx === 0" :rowspan="config.teams.length" class="font-weight-bold">
                              {{ machine }}
                            </td>
                            <td>{{ row.team }}</td>
                            <td v-for="w in weekCols" :key="w" class="pa-1" style="width: 90px">
                              <VTextField
                                v-model="row[w]"
                                type="number"
                                density="compact"
                                variant="plain"
                                hide-details
                                class="centered-input"
                                @blur="saveRow(row)"
                                @keyup.enter="saveRow(row)"
                              />
                            </td>
                            <td class="text-center font-weight-bold">{{ row.av ?? '-' }}</td>
                          </tr>
                        </template>
                      </tbody>
                    </VTable>
                  </VCard>
                </VCol>

            <!-- Performance rate% e ftr% -->
            <VCol cols="12" md="4">
              <VCard variant="outlined">
                <div class="py-1.5 px-3 bg-header border-b">
                  <span class="text-caption font-weight-bold text-high-emphasis text-error">Performance rate% / ftr%</span>
                </div>
                <VTable density="compact">
                  <tbody>
                    <tr v-if="deptMap[ref_]">
                      <td class="font-weight-bold">Performance rate%</td>
                      <td class="pa-1" style="width: 110px">
                        <VTextField
                          v-model="deptMap[ref_].performance_rate"
                          type="number"
                          density="compact"
                          variant="plain"
                          hide-details
                          class="centered-input"
                          @blur="saveDept(deptMap[ref_], 'performance_rate')"
                          @keyup.enter="saveDept(deptMap[ref_], 'performance_rate')"
                        />
                      </td>
                    </tr>
                    <tr v-if="deptMap[ref_]">
                      <td class="font-weight-bold">ftr%</td>
                      <td class="pa-1" style="width: 110px">
                        <VTextField
                          v-model="deptMap[ref_].ftr"
                          type="number"
                          density="compact"
                          variant="plain"
                          hide-details
                          class="centered-input"
                          @blur="saveDept(deptMap[ref_], 'ftr')"
                          @keyup.enter="saveDept(deptMap[ref_], 'ftr')"
                        />
                      </td>
                    </tr>
                  </tbody>
                </VTable>
              </VCard>

              <!-- Kf Km / Ckm (valori impianto, solo nel riquadro JACKETING) -->
              <template v-if="ref_ === 'jacketing'">
                <VCard v-for="metric in ['kfkm', 'ckm']" :key="metric" variant="outlined" class="mt-4">
                  <div class="py-1.5 px-3 bg-header border-b">
                    <span class="text-caption font-weight-bold text-high-emphasis text-error">{{ metric === 'kfkm' ? 'Kf Km' : 'Ckm' }}</span>
                  </div>
                  <VTable density="compact" class="text-no-wrap">
                    <thead>
                      <tr>
                        <th>Target</th>
                        <th v-for="(w, i) in weekCols" :key="w" class="text-center">{{ i + 1 }}°W</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-if="kmMap[metric]">
                        <td class="pa-1" style="width: 90px">
                          <VTextField
                            v-model="kmMap[metric].target"
                            type="number"
                            density="compact"
                            variant="plain"
                            hide-details
                            class="centered-input"
                            @blur="saveKm(kmMap[metric], 'target')"
                            @keyup.enter="saveKm(kmMap[metric], 'target')"
                          />
                        </td>
                        <td v-for="w in weekCols" :key="w" class="pa-1" style="width: 70px">
                          <VTextField
                            v-model="kmMap[metric][w]"
                            type="number"
                            density="compact"
                            variant="plain"
                            hide-details
                            class="centered-input"
                            @blur="saveKm(kmMap[metric], w)"
                            @keyup.enter="saveKm(kmMap[metric], w)"
                          />
                        </td>
                      </tr>
                    </tbody>
                  </VTable>
                </VCard>
              </template>
            </VCol>
          </VRow>
        </VCardText>
      </VCard>
    </template>

    <VSnackbar v-model="snackbar.show" :color="snackbar.color" :timeout="2000" location="top end">
      {{ snackbar.message }}
    </VSnackbar>
  </div>
</template>

<style scoped>
.centered-input :deep(input) {
  text-align: center;
}
</style>
