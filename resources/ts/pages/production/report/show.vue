<script setup lang="ts">
import ReportDeptCharts from '@/views/production/report/ReportDeptCharts.vue'
import ReportPlantCharts from '@/views/production/report/ReportPlantCharts.vue'
import ReportTargetCharts from '@/views/production/report/ReportTargetCharts.vue'

definePage({
  meta: {
    action: 'read',
    subject: 'Produzione-Report',
  },
})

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

const config = ref<any>({ departments: {} })
const tab = ref('')

const periodo = computed(() => `${year.value}-${String(month.value).padStart(2, '0')}`)
const departmentKeys = computed(() => Object.keys(config.value.departments || {}))

const loadConfig = async () => {
  const { data } = await useApi<any>(createUrl('/production/report/config'))
  if (data.value) {
    config.value = data.value
    tab.value = departmentKeys.value[0] || ''
  }
}

onMounted(loadConfig)
</script>

<template>
  <div>
    <VRow>
      <VCol cols="12">
        <VCard>
          <VCardText class="d-flex flex-wrap py-4 gap-4 align-center">
            <div class="text-h6">Report OEE%</div>
            <VSpacer />
            <VCol cols="6" sm="2">
              <VSelect v-model="month" :items="months" label="Mese" density="compact" />
            </VCol>
            <VCol cols="6" sm="2">
              <VSelect v-model="year" :items="years" label="Anno" density="compact" />
            </VCol>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <VRow>
      <VCol cols="12">
        <VTabs v-model="tab" class="v-tabs-pill" grow>
          <VTab v-for="ref_ in departmentKeys" :key="ref_" :value="ref_">
            {{ config.departments[ref_].label }}
          </VTab>
          <VTab value="plant">OEE Plant</VTab>
          <VTab value="target">Target</VTab>
        </VTabs>

        <VWindow v-model="tab" class="mt-4">
          <VWindowItem
            v-for="ref_ in departmentKeys"
            :key="ref_"
            :value="ref_"
            :eager="false"
          >
            <ReportDeptCharts
              :reference="ref_"
              :label="config.departments[ref_].label"
              :periodo="periodo"
            />
          </VWindowItem>
          <VWindowItem value="plant" :eager="false">
            <ReportPlantCharts :periodo="periodo" />
          </VWindowItem>
          <VWindowItem value="target" :eager="false">
            <ReportTargetCharts :periodo="periodo" />
          </VWindowItem>
        </VWindow>
      </VCol>
    </VRow>
  </div>
</template>
