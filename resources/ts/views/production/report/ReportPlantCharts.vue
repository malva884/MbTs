<script setup lang="ts">
import { ref, watch } from 'vue'
import { useTheme } from 'vuetify'
import { getColumnChartCustomConfig } from '@core/libs/apex-chart/apexCharConfig'

interface Props {
  periodo: string
}

const props = defineProps<Props>()

const vuetifyTheme = useTheme()
const key = ref(0)
const loading = ref(false)

const baseColumnConfig = (colors: string[]) => {
  const cfg = getColumnChartCustomConfig(vuetifyTheme.current.value)

  cfg.plotOptions = {
    ...(cfg.plotOptions || {}),
    bar: {
      ...(cfg.plotOptions?.bar || {}),
      distributed: true,
    },
  }

  cfg.colors = colors
  cfg.legend = { show: false }
  cfg.tooltip = {
    ...(cfg.tooltip || {}),
    theme: vuetifyTheme.current.value.dark ? 'dark' : 'light',
    y: {
      formatter(val: any) {
        const n = Number(val)

        return val === null || val === undefined || Number.isNaN(n) ? '-' : `${Math.round(n * 10) / 10} %`
      },
    },
  }

  return cfg
}

const fmtPct = (val: any) => {
  const n = Number(val)

  return val === null || val === undefined || val === '' || Number.isNaN(n) || n === 0
    ? ''
    : `${Math.round(n * 10) / 10} %`
}

const fmtNum = (val: any) => {
  const n = Number(val)

  return val === null || val === undefined || val === '' || Number.isNaN(n) || n === 0
    ? ''
    : `${Math.round(n * 10) / 10}`
}

// palette per barra come nel vecchio report
const teamColorsList = ['#e91e63', '#9c27b0', '#9575cd', '#673ab7']
const deptColorsList = ['#2196f3', '#00e59b', '#ffab00', '#ff5252']

const teamConfig = ref<any>(baseColumnConfig(teamColorsList))
const runtimeConfig = ref<any>(baseColumnConfig(deptColorsList))
const effConfig = ref<any>(baseColumnConfig(deptColorsList))
const ftrConfig = ref<any>(baseColumnConfig(deptColorsList))
const oeeConfig = ref<any>(baseColumnConfig(deptColorsList))

const teamSeries = ref<any[]>([])
const runtimeSeries = ref<any[]>([])
const effSeries = ref<any[]>([])
const ftrSeries = ref<any[]>([])
const oeeSeries = ref<any[]>([])

const setChart = (cfg: any, block: any, withPct = true) => {
  cfg.value.dataLabels = {
    ...(cfg.value.dataLabels || {}),
    formatter: withPct ? fmtPct : fmtNum,
  }
  cfg.value.xaxis = { ...(cfg.value.xaxis || {}), categories: block?.categories || [] }

  return [{ name: 'Valore', data: block?.data || [] }]
}

const loadCharts = async () => {
  if (!props.periodo)
    return

  loading.value = true
  try {
    const { data } = await useApi<any>(createUrl('/production/report/chart/plant', {
      query: { periodo: props.periodo },
    }))

    teamSeries.value = setChart(teamConfig, data.value?.team)
    runtimeSeries.value = setChart(runtimeConfig, data.value?.runtime, false)
    effSeries.value = setChart(effConfig, data.value?.eff)
    ftrSeries.value = setChart(ftrConfig, data.value?.ftr)
    oeeSeries.value = setChart(oeeConfig, data.value?.oee)

    key.value += 1
  }
  finally {
    loading.value = false
  }
}

watch(() => props.periodo, loadCharts)
onMounted(loadCharts)
</script>

<template>
  <VRow>
    <VCol cols="12" md="4">
      <VCard variant="outlined" class="h-100">
        <div class="py-2.5 px-4 bg-header border-b d-flex align-center gap-2">
          <VIcon icon="tabler-users" color="primary" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">Monthly Team Plant eff% Av</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="300" :options="teamConfig" :series="teamSeries" />
        </VCardText>
      </VCard>
    </VCol>

    <VCol cols="12" md="4">
      <VCard variant="outlined" class="h-100">
        <div class="py-2.5 px-4 bg-header border-b d-flex align-center gap-2">
          <VIcon icon="tabler-gauge" color="info" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">Av Run Time</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="300" :options="runtimeConfig" :series="runtimeSeries" />
        </VCardText>
      </VCard>
    </VCol>

    <VCol cols="12" md="4">
      <VCard variant="outlined" class="h-100">
        <div class="py-2.5 px-4 bg-header border-b d-flex align-center gap-2">
          <VIcon icon="tabler-chart-histogram" color="warning" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">Eff% Average Month</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="300" :options="effConfig" :series="effSeries" />
        </VCardText>
      </VCard>
    </VCol>

    <VCol cols="12" md="6">
      <VCard variant="outlined" class="h-100">
        <div class="py-2.5 px-4 bg-header border-b d-flex align-center gap-2">
          <VIcon icon="tabler-check" color="secondary" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">FTR %</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="300" :options="ftrConfig" :series="ftrSeries" />
        </VCardText>
      </VCard>
    </VCol>

    <VCol cols="12" md="6">
      <VCard variant="outlined" class="h-100">
        <div class="py-2.5 px-4 bg-header border-b d-flex align-center gap-2">
          <VIcon icon="tabler-chart-line" color="success" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">OEE %</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="300" :options="oeeConfig" :series="oeeSeries" />
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>
