<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import { useTheme } from 'vuetify'
import { getColumnChartCustomConfig } from '@core/libs/apex-chart/apexCharConfig'

interface Props {
  reference: string
  periodo: string
  label: string
}

const props = defineProps<Props>()

const vuetifyTheme = useTheme()
const key = ref(0)
const loading = ref(false)

const weekSeries = ref<any[]>([])
const weekCategories = ref<string[]>([])
const avSeries = ref<any[]>([])
const teamSeries = ref<any[]>([])
const teamCategories = ref<string[]>([])
const rateSeries = ref<any[]>([])
const rateCategories = ref<string[]>([])

const baseColumnConfig = () => {
  const cfg = getColumnChartCustomConfig(vuetifyTheme.current.value)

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

const weekConfig = ref<any>(baseColumnConfig())
const avConfig = ref<any>(baseColumnConfig())
const teamConfig = ref<any>(baseColumnConfig())
const rateConfig = ref<any>(baseColumnConfig())

// barre orizzontali per il performance rate (stile vecchio grafico run time)
rateConfig.value.plotOptions = {
  ...(rateConfig.value.plotOptions || {}),
  bar: {
    ...(rateConfig.value.plotOptions?.bar || {}),
    horizontal: true,
    barHeight: '50%',
  },
}
rateConfig.value.colors = ['#00cfe8']
avConfig.value.colors = ['#7367f0']
teamConfig.value.colors = ['#28c76f']

const fmtPct = (val: any) => {
  const n = Number(val)

  return val === null || val === undefined || val === '' || Number.isNaN(n) || n === 0
    ? ''
    : `${Math.round(n * 10) / 10} %`
}

for (const cfg of [weekConfig, avConfig, teamConfig, rateConfig]) {
  cfg.value.dataLabels = {
    ...(cfg.value.dataLabels || {}),
    formatter: fmtPct,
  }
}

// grafico multi-serie (settimane): valori dentro le barre, colore contrastato per serie
weekConfig.value.plotOptions = {
  ...(weekConfig.value.plotOptions || {}),
  bar: {
    ...(weekConfig.value.plotOptions?.bar || {}),
    dataLabels: {
      position: 'center',
    },
  },
}
weekConfig.value.dataLabels = {
  ...(weekConfig.value.dataLabels || {}),
  enabled: true,
  offsetY: 0,
  formatter(val: any) {
    const n = Number(val)

    return val === null || val === undefined || Number.isNaN(n) || n === 0
      ? ''
      : `${Math.round(n)}%`
  },
  style: {
    fontSize: '11px',
    fontWeight: 700,
    colors: ['#ffffff', '#0f172a', '#0f172a', '#ffffff', '#ffffff'],
  },
}

const loadCharts = async () => {
  if (!props.periodo)
    return

  loading.value = true
  try {
    const [
      { data: dept },
      { data: rate },
    ] = await Promise.all([
      useApi<any>(createUrl('/production/report/chart/department', {
        query: { periodo: props.periodo, operation: props.reference },
      })),
      useApi<any>(createUrl('/production/report/chart/department-rate', {
        query: { periodo: props.periodo, operation: props.reference },
      })),
    ])

    weekSeries.value = (Array.isArray(dept.value?.series) ? dept.value.series : [])
      .filter((s: any) => (s.data || []).some((v: any) => v !== null && v !== undefined))

    const weekTextColors = weekSeries.value.map((s: any) => {
      const name = s.name || ''
      if (name.includes('2') || name.includes('3'))
        return '#0f172a' // scuro su verde e giallo

      return '#ffffff' // bianco su blu e rosso
    })

    weekConfig.value.dataLabels = {
      ...(weekConfig.value.dataLabels || {}),
      style: {
        fontSize: '11px',
        fontWeight: 700,
        colors: weekTextColors,
      },
    }

    weekCategories.value = dept.value?.categories || []
    avSeries.value = dept.value?.av ? [dept.value.av] : []
    teamSeries.value = dept.value?.effTeam ? [dept.value.effTeam] : []
    teamCategories.value = dept.value?.categoriesTeam || []
    rateSeries.value = [{ name: 'Performance %', data: rate.value?.data || [] }]
    rateCategories.value = rate.value?.categories || []

    weekConfig.value.xaxis = { ...(weekConfig.value.xaxis || {}), categories: weekCategories.value }
    avConfig.value.xaxis = { ...(avConfig.value.xaxis || {}), categories: weekCategories.value }
    teamConfig.value.xaxis = { ...(teamConfig.value.xaxis || {}), categories: teamCategories.value }
    rateConfig.value.xaxis = { ...(rateConfig.value.xaxis || {}), categories: rateCategories.value }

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
    <VCol cols="12" md="6">
      <VCard variant="outlined" class="h-100">
        <div class="py-2.5 px-4 bg-header border-b d-flex align-center gap-2">
          <VIcon icon="tabler-chart-bar" color="primary" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">{{ label }} — Availability% x Week</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="320" :options="weekConfig" :series="weekSeries" />
        </VCardText>
      </VCard>
    </VCol>

    <VCol cols="12" md="6">
      <VCard variant="outlined" class="h-100">
        <div class="py-2.5 px-4 bg-header border-b d-flex align-center gap-2">
          <VIcon icon="tabler-chart-histogram" color="primary" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">{{ label }} — Eff% Average</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="320" :options="avConfig" :series="avSeries" />
        </VCardText>
      </VCard>
    </VCol>

    <VCol cols="12" md="6">
      <VCard variant="outlined" class="h-100">
        <div class="py-2.5 px-4 bg-header border-b d-flex align-center gap-2">
          <VIcon icon="tabler-users" color="success" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">{{ label }} — Eff% Team</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="320" :options="teamConfig" :series="teamSeries" />
        </VCardText>
      </VCard>
    </VCol>

    <VCol cols="12" md="6">
      <VCard variant="outlined" class="h-100">
        <div class="py-2.5 px-4 bg-header border-b d-flex align-center gap-2">
          <VIcon icon="tabler-gauge" color="info" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">{{ label }} — Performance Rate%</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="320" :options="rateConfig" :series="rateSeries" />
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>
