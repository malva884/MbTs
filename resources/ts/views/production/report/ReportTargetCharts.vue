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

const baseColumnConfig = () => {
  const cfg = getColumnChartCustomConfig(vuetifyTheme.current.value)

  cfg.plotOptions = {
    ...(cfg.plotOptions || {}),
    bar: {
      ...(cfg.plotOptions?.bar || {}),
      columnWidth: '55%',
    },
  }

  cfg.colors = ['#00e59b']

  // legend custom: Actual (colonne) + Target (marker viola sui goals)
  cfg.legend = {
    show: true,
    showForSingleSeries: true,
    customLegendItems: ['Actual', 'Target'],
    position: 'bottom',
    markers: { fillColors: ['#00e59b', '#775dd0'] },
    labels: { colors: cfg.legend?.labels?.colors },
  }

  cfg.tooltip = {
    ...(cfg.tooltip || {}),
    theme: vuetifyTheme.current.value.dark ? 'dark' : 'light',
    y: {
      formatter(val: any) {
        const n = Number(val)

        return val === null || val === undefined || Number.isNaN(n) ? '-' : `${n}`
      },
    },
  }

  cfg.dataLabels = {
    enabled: true,
    formatter(val: any) {
      const n = Number(val)

      return val === null || val === undefined || Number.isNaN(n) || n === 0 ? '' : `${n}`
    },
  }
  cfg.yaxis = {
    ...(cfg.yaxis || {}),
    labels: {
      ...(cfg.yaxis?.labels || {}),
      show: true,
      formatter(val: number) {
        return `${val}`
      },
    },
  }

  return cfg
}

const kfkmConfig = ref<any>(baseColumnConfig())
const ckmConfig = ref<any>(baseColumnConfig())

const kfkmSeries = ref<any[]>([])
const ckmSeries = ref<any[]>([])

// serie con goals: il punto porta il trattino viola del target
const buildSeries = (block: any) => {
  const actual: any[] = block?.actual || []
  const target: any[] = block?.target || []
  const categories: string[] = block?.categories || []

  const data = categories.map((cat: string, i: number) => {
    const point: any = { x: cat, y: actual[i] ?? null }
    if (target[i] !== null && target[i] !== undefined && target[i] > 0) {
      point.goals = [{
        name: 'Target',
        value: target[i],
        strokeHeight: 5,
        strokeColor: '#775dd0',
      }]
    }

    return point
  })

  return [{ name: 'Actual', data }]
}

const loadCharts = async () => {
  if (!props.periodo)
    return

  loading.value = true
  try {
    const { data } = await useApi<any>(createUrl('/production/report/chart/target', {
      query: { periodo: props.periodo },
    }))

    kfkmSeries.value = buildSeries(data.value?.kfkm)
    ckmSeries.value = buildSeries(data.value?.ckm)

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
          <VIcon icon="tabler-target-arrow" color="primary" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">Kf Km</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="300" :options="kfkmConfig" :series="kfkmSeries" />
        </VCardText>
      </VCard>
    </VCol>

    <VCol cols="12" md="6">
      <VCard variant="outlined" class="h-100">
        <div class="py-2.5 px-4 bg-header border-b d-flex align-center gap-2">
          <VIcon icon="tabler-target-arrow" color="error" size="18" />
          <span class="text-caption font-weight-bold text-high-emphasis">Ckm</span>
        </div>
        <VCardText class="pa-2">
          <VueApexCharts :key="key" type="bar" height="300" :options="ckmConfig" :series="ckmSeries" />
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>
