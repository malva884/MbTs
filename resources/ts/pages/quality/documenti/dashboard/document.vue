<script setup lang="ts">
import { useRouter } from 'vue-router'
import { VDataTableServer } from 'vuetify/labs/VDataTable'
import moment from 'moment'
import { useI18n } from 'vue-i18n'
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { PDFDocument } from 'pdf-lib'
import {can} from '@layouts/plugins/casl'
import DefineAbilities from '@/plugins/casl/DefineAbilities'

definePage({
  meta: { action: 'list', subject: 'Qualita-ValidazioneDocumenti' },
})

const { t } = useI18n()
const router = useRouter()

// State Management
const itemsPerPage = ref(10)
const loading = ref(false)
const totalItems = ref(0)
const page = ref(1)
const sortBy = ref('created_at')
const orderBy = ref('asc')
const serverItems = ref<any[]>([])

// Filters
const filters = ref({ riferimento: '', stato: null, dal: null as string | null, al: null as string | null })
const dateRange = ref<string | null>(null)

const onDateRangeChange = () => {
  if (dateRange.value && dateRange.value.includes(' to ')) {
    const parts = dateRange.value.split(' to ')
    filters.value.dal = parts[0] || null
    filters.value.al = parts[1] || null
  } else {
    filters.value.dal = dateRange.value || null
    filters.value.al = null
  }
  loadItems()
}

// UI States
const isLoading = ref(false)
const dialogs = ref({ approve: false })
const snackbar = ref({ visible: false, message: '', color: '' })

// Riferimento all'iframe nascosto per iniettare la stampa di Windows
const printIframeRef = ref<HTMLIFrameElement | null>(null)

// Gestione del file selezionato per l'anteprima laterale (Split View)
const selectedDriveId = ref<string | null>(null)

// IDs dei DDC selezionati per la stampa multipla
const selectedDdcIds = ref<string[]>([])
const isBulkPrinting = ref(false)

// Dialog dettagli commessa
const commessaDialog = ref(false)
const commessaDetails = ref<any>(null)
const isLoadingCommessa = ref(false)

// Dialog file in pending su Drive (commessa mancante / non riconosciuti)
const pendingDialog = ref(false)
const pendingTab = ref<'missing_workflow' | 'not_recognized'>('missing_workflow')
const pendingLoading = ref(false)
const pendingFiles = ref<{ missing_workflow: any[]; not_recognized: any[] }>({ missing_workflow: [], not_recognized: [] })
const retryingPaths = ref<string[]>([])
const isRetryingAll = ref(false)

const pendingTotal = computed(() =>
  (pendingFiles.value.missing_workflow?.length || 0) + (pendingFiles.value.not_recognized?.length || 0)
)

const statoOptions = [
  { text: 'Da Fare', value: 'DA-FARE' },
  { text: 'Da Verificare', value: 'DA-VERIFICARE' },
  { text: 'DDC OK', value: 'DDC-OK' },
  { text: 'ORDINE OK', value: 'ORDINE-OK' },
  { text: 'Sospeso', value: 'SOSPESO' },
]

const editedItem = ref<any>({ id: undefined, nome_file: '', riferimento: '', stato: 'DA-FARE' })

const resolveSemaforo = (stato: string | null | undefined) => {
  const statoEffettivo = (stato || 'DA-FARE').toUpperCase().trim()

  const map: Record<string, { color: string; label: string; icon: string }> = {
    'DA-FARE': { color: 'error', label: 'Da Fare', icon: 'tabler-point-filled' },
    'DA-VERIFICARE': { color: 'info', label: 'Da Verificare', icon: 'tabler-point-filled' },
    'DDC-OK':  { color: 'warning', label: 'DDC OK', icon: 'tabler-point-filled' },
    'ORDINE-OK':  { color: 'success', label: 'ORDINE OK', icon: 'tabler-circle-check-filled' },
    'APPROVATO': { color: 'success', label: 'ORDINE OK', icon: 'tabler-circle-check-filled' },
    'PENDENTE':  { color: 'warning', label: 'DDC OK', icon: 'tabler-point-filled' },
  }

  return map[statoEffettivo] || { color: 'secondary', label: 'Da Fare', icon: 'tabler-point' }
}

const loadItems = async () => {
  loading.value = true
  try {
    const { data: resultData } = await useApi<any>(createUrl('/qt/document/pending-list', {
      query: {
        page: page.value,
        itemsPerPage: itemsPerPage.value,
        sortBy: sortBy.value,
        orderBy: orderBy.value,
        riferimento: filters.value.riferimento,
        stato: filters.value.stato,
        dal: filters.value.dal,
        al: filters.value.al,
      },
    }))

    if (resultData.value) {
      const raw = resultData.value
      serverItems.value = Array.isArray(raw) ? raw : (raw.data || [])
      totalItems.value = raw.total || serverItems.value.length
      praticheDaProcessare.value = raw.pratiche_da_processare || 0
      praticheSospese.value = raw.pratiche_sospese || 0
    } else {
      serverItems.value = []
      totalItems.value = 0
    }
  } catch (error) {
    console.error("Errore nel caricamento dei dati", error)
  } finally {
    loading.value = false
  }
}

const updateOptions = (options: any) => {
  sortBy.value = options.sortBy[0]?.key || 'created_at'
  orderBy.value = options.sortBy[0]?.order || 'asc'
  page.value = options.page
  itemsPerPage.value = options.itemsPerPage
  loadItems()
}

const showSnackbar = (msg: string, col = 'success') => {
  snackbar.value = { visible: true, message: msg, color: col }
}

const openActionDialog = (item: any) => {
  const rawItem = item.raw ? item.raw : item
  editedItem.value = { ...rawItem }
  dialogs.value.approve = true
}

const confirmApprove = async () => {
  isLoading.value = true
  try {
    const returnData = await $api('/qt/document/quality-approve', {
      method: 'POST',
      body: {
        wf_document_id: editedItem.value.id,
        attuale_stato: editedItem.value.stato,
      },
    })

    if (returnData) {
      await loadItems()
      if (editedItem.value.id_file_drive === selectedDriveId.value && editedItem.value.stato === 'DDC-OK') {
        selectedDriveId.value = null
      }
      dialogs.value.approve = false
      showSnackbar('Stato avanzato con successo.')
    } else {
      showSnackbar('Errore durante l\'aggiornamento', 'error')
    }
  } catch (e) {
    console.log(e)
    showSnackbar('Errore di rete o del server', 'error')
  } finally {
    isLoading.value = false
  }
}

function previewFile(driveId: string) {
  if (!driveId) return
  selectedDriveId.value = (selectedDriveId.value === driveId) ? null : driveId
}

const userOpenFile = async (id: string | number, nomeFile?: string) => {

  try {
    await $api(`/workflow/commesse/userOpenFile/${id}`, {
      method: 'POST',
    })
    showSnackbar(nomeFile ? `Apertura: ${nomeFile}` : 'Apertura e sblocco file eseguiti.')
    await loadItems()
  } catch (error) {
    showSnackbar('Impossibile elaborare l\'apertura del file', 'error')
  } finally {

  }
}

function printDriveFileHidden(driveId: string) {
  if (!driveId || !printIframeRef.value) return

  showSnackbar('Preparazione del documento per la stampa...', 'info')
  const printUrl = `https://drive.google.com/file/d/${driveId}/preview`
  printIframeRef.value.src = printUrl

  printIframeRef.value.onload = () => {
    try {
      const iframeWindow = printIframeRef.value?.contentWindow
      if (iframeWindow) {
        iframeWindow.focus()
        iframeWindow.print()
      }
    } catch (e) {
      const fallbackUrl = `https://drive.google.com/file/d/${driveId}/view?usp=sharing`
      const newWindow = window.open(fallbackUrl, '_blank')
      if (newWindow) {
        newWindow.onload = () => { newWindow.print() }
      }
    }
  }
}

// Auto-refresh
const autoRefresh = ref(false)
let autoRefreshTimer: ReturnType<typeof setInterval> | null = null

const toggleAutoRefresh = () => {
  autoRefresh.value = !autoRefresh.value
  if (autoRefresh.value) {
    autoRefreshTimer = setInterval(loadItems, 60000)
  } else {
    if (autoRefreshTimer) clearInterval(autoRefreshTimer)
    autoRefreshTimer = null
  }
}

const googleDrivePreviewUrl = computed(() => {
  if (!selectedDriveId.value) return ''
  return `https://drive.google.com/file/d/${selectedDriveId.value}/preview`
})

const praticheDaProcessare = ref(0)
const praticheSospese = ref(0)

const headers = computed(() => [
  { title: '', key: 'ddc_select', width: '40px', sortable: false },
  { title: 'Stato', key: 'stato', width: '120px', sortable: true },
  { title: 'Eseguito da', key: 'eseguito_da', width: '150px', sortable: false },
  { title: 'DDT/Distinta', key: 'nome_file', sortable: true },
  { title: 'Commessa', key: 'riferimento', sortable: true },
  { title: 'Data Caricamento', key: 'created_at', width: '160px', sortable: true },
  { title: '', key: 'actions', sortable: false, width: '180px', align: 'end' },
])

const getDdcDriveId = (item: any) => {
  const raw = item.raw ? item.raw : item
  return raw.id_file_drive_ddc || null
}

const toggleDdcSelection = (item: any) => {
  const ddcId = getDdcDriveId(item)
  if (!ddcId) return

  const index = selectedDdcIds.value.indexOf(ddcId)
  if (index > -1) {
    selectedDdcIds.value.splice(index, 1)
  } else {
    selectedDdcIds.value.push(ddcId)
  }
}

const isDdcSelected = (item: any) => {
  const ddcId = getDdcDriveId(item)
  return ddcId ? selectedDdcIds.value.includes(ddcId) : false
}

const printBulkDdc = async () => {
  if (selectedDdcIds.value.length === 0) {
    showSnackbar('Seleziona almeno un documento DDC da stampare.', 'warning')
    return
  }

  isBulkPrinting.value = true
  try {
    const result = await $api<any>('/qt/document/print-ddc-bulk', {
      method: 'POST',
      body: { drive_ids: selectedDdcIds.value },
    })

    if (result?.pdfs?.length) {
      showSnackbar(`Download di ${result.pdfs.length} DDC, unione in corso...`, 'info')

      const mergedPdf = await PDFDocument.create()

      for (const pdfItem of result.pdfs) {
        const pdfBytes = Uint8Array.from(atob(pdfItem.data), c => c.charCodeAt(0))
        const srcPdf = await PDFDocument.load(pdfBytes, { ignoreEncryption: true })
        const pages = await mergedPdf.copyPages(srcPdf, srcPdf.getPageIndices())
        pages.forEach(p => mergedPdf.addPage(p))
      }

      const mergedBytes = await mergedPdf.save()
      const blob = new Blob([mergedBytes], { type: 'application/pdf' })
      const url = window.URL.createObjectURL(blob)

      // Usa un iframe nascosto per evitare il blocco popup del browser
      const printFrame = document.createElement('iframe')
      printFrame.style.position = 'fixed'
      printFrame.style.right = '0'
      printFrame.style.bottom = '0'
      printFrame.style.width = '0'
      printFrame.style.height = '0'
      printFrame.style.border = 'none'
      printFrame.src = url
      document.body.appendChild(printFrame)

      printFrame.onload = () => {
        try {
          printFrame.contentWindow?.focus()
          printFrame.contentWindow?.print()
        } catch (e) {
          console.error('Errore stampa iframe', e)
          // Fallback: apre in una nuova scheda
          window.open(url, '_blank')
        }

        // Pulizia dopo 60 secondi
        setTimeout(() => {
          window.URL.revokeObjectURL(url)
          printFrame.remove()
        }, 60000)
      }

      showSnackbar(`${result.pdfs.length} DDC uniti pronti per la stampa.`)
      selectedDdcIds.value = []
    } else {
      showSnackbar('Errore durante il download dei DDC.', 'error')
    }
  } catch (error) {
    console.error('Errore stampa bulk DDC', error)
    showSnackbar('Errore di rete o del server durante la stampa multipla.', 'error')
  } finally {
    isBulkPrinting.value = false
  }
}

const isSuspending = ref<string | number | null>(null)

const toggleSuspend = async (item: any) => {
  const raw = item.raw ? item.raw : item
  isSuspending.value = raw.id
  try {
    const result = await $api<any>('/qt/document/toggle-suspend', {
      method: 'POST',
      body: { wf_document_id: raw.id },
    })
    showSnackbar(result?.message || 'Operazione completata.')
    await loadItems()
  } catch (e) {
    console.error(e)
    showSnackbar('Errore durante la sospensione della pratica', 'error')
  } finally {
    isSuspending.value = null
  }
}

const loadPendingFiles = async () => {
  pendingLoading.value = true
  try {
    const result = await $api<any>('/qt/document/pending-files', { method: 'GET' })
    pendingFiles.value = result?.files || { missing_workflow: [], not_recognized: [] }
  } catch (error) {
    console.error('Errore caricamento file pending', error)
    showSnackbar('Errore nel caricamento dei file in pending.', 'error')
  } finally {
    pendingLoading.value = false
  }
}

const openPendingDialog = async () => {
  pendingDialog.value = true
  if (pendingFiles.value.missing_workflow.length === 0 && pendingFiles.value.not_recognized.length > 0) {
    pendingTab.value = 'not_recognized'
  }
  await loadPendingFiles()
}

const retryPendingFile = async (file: any, type: 'missing_workflow' | 'not_recognized') => {
  if (retryingPaths.value.includes(file.path)) return
  retryingPaths.value.push(file.path)
  try {
    const result = await $api<any>('/qt/document/retry-pending-file', {
      method: 'POST',
      body: { path: file.path, type },
    })
    showSnackbar(result?.message || 'Elaborazione rilanciata.')
    // Il file è stato spostato in processing: rimuovilo dalla lista pending
    pendingFiles.value[type] = pendingFiles.value[type].filter((f: any) => f.path !== file.path)
  } catch (error: any) {
    console.error('Errore rilancio file pending', error)
    showSnackbar(error?.data?.error || 'Errore durante il rilancio del file.', 'error')
  } finally {
    retryingPaths.value = retryingPaths.value.filter(p => p !== file.path)
  }
}

const retryAllPending = async (type: 'missing_workflow' | 'not_recognized') => {
  const files = pendingFiles.value[type] || []
  if (files.length === 0) return

  isRetryingAll.value = true
  let ok = 0
  let ko = 0
  for (const file of [...files]) {
    try {
      await $api<any>('/qt/document/retry-pending-file', {
        method: 'POST',
        body: { path: file.path, type },
      })
      pendingFiles.value[type] = pendingFiles.value[type].filter((f: any) => f.path !== file.path)
      ok++
    } catch {
      ko++
    }
  }
  isRetryingAll.value = false
  showSnackbar(
    ko === 0 ? `${ok} file rilanciati con successo.` : `${ok} file rilanciati, ${ko} errori.`,
    ko === 0 ? 'success' : 'warning'
  )
}

const openCommessaDetails = async (riferimento: string) => {
  if (!riferimento) return
  isLoadingCommessa.value = true
  commessaDialog.value = true
  commessaDetails.value = null

  try {
    const result = await $api<any>(`/qt/document/commessa-details?riferimento=${encodeURIComponent(riferimento)}`, {
      method: 'GET',
    })
    commessaDetails.value = result
  } catch (error) {
    console.error('Errore caricamento dettagli commessa', error)
    showSnackbar('Errore nel caricamento dei dettagli commessa.', 'error')
  } finally {
    isLoadingCommessa.value = false
  }
}

onMounted(() => {
  loadItems()
  loadPendingFiles()
})
onUnmounted(() => { if (autoRefreshTimer) clearInterval(autoRefreshTimer) })
</script>

<template>
  <VRow class="pa-4 app-quality-container" no-gutters>
    <VSnackbar v-model="snackbar.visible" transition="scroll-y-reverse-transition" location="top center" :color="snackbar.color">
      {{ snackbar.message }}
    </VSnackbar>

    <iframe ref="printIframeRef" style="display: none; width: 0; height: 0; border: none;"></iframe>

    <VCol :cols="selectedDriveId ? 7 : 12" class="transition-all pr-4">

      <div class="d-flex justify-between align-center mb-6">
        <div>
          <h1 class="text-h4 font-weight-bold tracking-tight text-high-emphasis mb-1">Controllo Qualità</h1>
          <p class="text-sm text-muted mb-0">Monitora e approva i documenti in coda di lavorazione.</p>
        </div>
        <div class="d-flex align-center gap-3">
          <VChip variant="flat" color="primary" size="small" class="font-weight-bold">
            {{ praticheDaProcessare }} Pratiche
          </VChip>
          <VChip
            v-if="praticheSospese > 0"
            variant="flat"
            color="warning"
            size="small"
            class="font-weight-bold cursor-pointer"
            title="Clicca per vedere le pratiche sospese"
            @click="filters.stato = 'SOSPESO'; loadItems()"
          >
            {{ praticheSospese }} Sospese
          </VChip>
          <VBtn
            variant="tonal"
            :color="pendingTotal > 0 ? 'error' : 'secondary'"
            size="small"
            prepend-icon="tabler-file-alert"
            title="File in pending su Drive (commessa mancante o non riconosciuti)"
            @click="openPendingDialog"
          >
            Pending
            <VBadge
              v-if="pendingTotal > 0"
              :content="pendingTotal"
              color="error"
              inline
              class="ml-1"
            />
          </VBtn>
          <VBtn
            :loading="isBulkPrinting"
            :disabled="selectedDdcIds.length === 0"
            color="primary"
            variant="tonal"
            size="small"
            prepend-icon="tabler-printer"
            @click="printBulkDdc"
          >
            Stampa DDC ({{ selectedDdcIds.length }})
          </VBtn>
          <VBtn
            :icon="autoRefresh ? 'tabler-player-stop' : 'tabler-refresh'"
            :color="autoRefresh ? 'success' : 'secondary'"
            :variant="autoRefresh ? 'tonal' : 'text'"
            density="comfortable"
            size="small"
            :title="autoRefresh ? 'Aggiornamento automatico attivo (1 min) — clicca per disattivare' : 'Attiva aggiornamento automatico'"
            @click="toggleAutoRefresh"
          />
        </div>
      </div>

      <VCard variant="flat" class="filter-card border mb-6 pa-4">
        <VRow class="align-center" dense>
          <VCol cols="12" sm="4">
            <AppTextField
              v-model="filters.riferimento"
              placeholder="Filtra per Documento..."
              clearable
              density="compact"
              hide-details
              prepend-inner-icon="tabler-search"
              class="modern-input"
              @focusout="loadItems"
            />
          </VCol>
          <VCol cols="12" sm="3">
            <AppSelect
              v-model="filters.stato"
              placeholder="Tutti gli stati"
              :items="statoOptions"
              item-title="text"
              item-value="value"
              clearable
              density="compact"
              hide-details
              class="modern-input"
              @update:model-value="loadItems"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <AppDateTimePicker
              v-model="dateRange"
              placeholder="Seleziona periodo..."
              :config="{ mode: 'range' }"
              clearable
              density="compact"
              hide-details
              class="modern-input"
              @update:model-value="onDateRangeChange"
            />
          </VCol>
          <VCol cols="auto">
            <VBtn icon="tabler-refresh" variant="text" color="secondary" density="comfortable" @click="loadItems" />
          </VCol>
        </VRow>
      </VCard>

      <VCard variant="flat" class="border table-card">
        <VDataTableServer
          v-model:items-per-page="itemsPerPage"
          :headers="headers"
          :items="serverItems"
          :items-length="totalItems"
          :loading="loading"
          density="comfortable"
          class="premium-table"
          @update:options="updateOptions"
        >
          <template #item.ddc_select="{ item }">
            <VCheckbox
              :model-value="isDdcSelected(item)"
              :disabled="!getDdcDriveId(item)"
              density="compact"
              hide-details
              color="primary"
              :title="getDdcDriveId(item) ? 'Seleziona per stampa multipla' : 'Nessun DDC disponibile'"
              @update:model-value="toggleDdcSelection(item)"
            />
          </template>

          <template #item.stato="{ item }">
            <VChip v-if="item.raw?.sospeso || item.sospeso" color="warning" variant="tonal" size="small" class="font-weight-bold style-badge">
              <VIcon icon="tabler-pause" size="10" class="mr-1" />
              Sospeso
            </VChip>
            <VChip v-else :color="resolveSemaforo(item.raw?.stato || item.stato).color" variant="tonal" size="small" class="font-weight-bold style-badge">
              <VIcon :icon="resolveSemaforo(item.raw?.stato || item.stato).icon" size="10" class="mr-1" />
              {{ resolveSemaforo(item.raw?.stato || item.stato).label }}
            </VChip>
          </template>

          <template #item.eseguito_da="{ item }">
            <span class="text-sm text-medium-emphasis">
              {{ item.raw?.eseguito_da || item.eseguito_da || '—' }}
            </span>
          </template>

          <template #item.riferimento="{ item }">
            <VIcon
              icon="tabler-info-circle"
              size="18"
              class="mr-2 text-primary cursor-pointer"
              title="Dettagli commessa"
              @click.stop="openCommessaDetails(item.raw?.riferimento || item.riferimento)"
            />
            <div
              class="file-link-wrapper d-inline-flex align-center cursor-pointer"
              :class="{ 'text-active-preview': selectedDriveId === (item.raw?.id_file_drive || item.id_file_drive) }"
              @click="previewFile(item.raw?.id_file_drive_commessa || item.id_file_drive_commessa)"
            >
              <span class="file-text text-sm">{{ item.raw?.riferimento || item.riferimento }}</span>
              <VIcon
                :icon="selectedDriveId === (item.raw?.id_file_drive_commessa || item.id_file_drive_commessa) ? 'tabler-eye-off' : 'tabler-layout-sidebar-right-expand'"
                size="14"
                class="ml-2 open-indicator"
              />
            </div>
          </template>

          <template #item.nome_file="{ item }">
            <VIcon v-if="can(DefineAbilities.document_quality_create.action, DefineAbilities.document_quality_create.subject)" icon="tabler-writing" size="18" class="mr-2 text-muted file-icon" @click="userOpenFile(item.id)" />

            <div
              class="file-link-wrapper d-inline-flex align-center cursor-pointer"
              :class="{ 'text-active-preview': selectedDriveId === (item.raw?.id_file_drive || item.id_file_drive) }"
              @click="previewFile(item.raw?.id_file_drive || item.id_file_drive)"
            >
              <span class="file-text text-sm">{{ item.raw?.nome_file || item.nome_file }}</span>
              <VIcon
                :icon="selectedDriveId === (item.raw?.id_file_drive || item.id_file_drive) ? 'tabler-eye-off' : 'tabler-layout-sidebar-right-expand'"
                size="14"
                class="ml-2 open-indicator"
              />
            </div>
          </template>

          <template #item.created_at="{ item }">
            <span class="text-sm text-medium-emphasis">
              {{ (item.raw?.created_at || item.created_at) ? moment(item.raw?.created_at || item.created_at).format('DD MMM, HH:mm') : '—' }}
            </span>
          </template>

          <template #item.actions="{ item }">
            <div class="d-flex justify-end align-center gap-1">

              <VBtn
                icon="tabler-printer"
                :variant="(item.raw?.id_file_drive_ddc || item.id_file_drive_ddc) ? 'tonal' : 'text'"
                :color="(item.raw?.id_file_drive_ddc || item.id_file_drive_ddc) ? 'primary' : 'secondary'"
                :disabled="!(item.raw?.id_file_drive_ddc || item.id_file_drive_ddc)"
                density="comfortable"
                size="small"
                title="Stampa DDC"
                @click.stop="printDriveFileHidden(item.raw?.id_file_drive_ddc || item.id_file_drive_ddc)"
              />

              <VBtn
                :icon="selectedDriveId === (item.raw?.id_file_drive || item.id_file_drive) ? 'tabler-eye-off' : 'tabler-eye'"
                :color="selectedDriveId === (item.raw?.id_file_drive || item.id_file_drive) ? 'primary' : 'secondary'"
                variant="text"
                density="comfortable"
                size="small"
                title="Anteprima a schermo"
                @click.stop="previewFile(item.raw?.id_file_drive || item.id_file_drive)"
              />

              <VBtn
                :icon="(item.raw?.sospeso || item.sospeso) ? 'tabler-player-play' : 'tabler-pause'"
                :color="(item.raw?.sospeso || item.sospeso) ? 'warning' : 'secondary'"
                :loading="isSuspending === (item.raw?.id || item.id)"
                variant="text"
                density="comfortable"
                size="small"
                :title="(item.raw?.sospeso || item.sospeso) ? 'Riattiva pratica' : 'Sospendi pratica'"
                @click.stop="toggleSuspend(item)"
              />

              <VBtn
                v-if="can(DefineAbilities.document_quality_create.action, DefineAbilities.document_quality_create.subject)"
                :variant="(item.raw?.stato || item.stato) === 'ORDINE-OK' ? 'tonal' : 'elevated'"
                :color="(item.raw?.stato || item.stato) === 'ORDINE-OK' ? 'secondary' : 'success'"
                :icon="(item.raw?.stato || item.stato) === 'ORDINE-OK' ? 'tabler-check' : 'tabler-chevron-right'"
                :disabled="(item.raw?.stato || item.stato) === 'ORDINE-OK' || !!(item.raw?.sospeso || item.sospeso)"
                density="comfortable"
                size="small"
                class="ml-1 approval-btn shadow-sm"
                :class="{ 'approved-done': (item.raw?.stato || item.stato) === 'ORDINE-OK' }"
                title="Avanza Fase"
                @click.stop="openActionDialog(item)"
              />
            </div>
          </template>
        </VDataTableServer>
      </VCard>
    </VCol>

    <VCol v-if="selectedDriveId" cols="5" class="transition-all preview-sidebar-column">
      <VCard variant="flat" class="border preview-container-card d-flex flex-column">

        <div class="d-flex align-center justify-between pa-3 border-b bg-light-translucent">
          <div class="d-flex align-center text-sm font-weight-bold text-high-emphasis">
            <VIcon icon="tabler-file-analytics" class="mr-2 text-primary" size="20" />
            Ispezione Documento
          </div>
          <VBtn icon="tabler-x" variant="text" density="comfortable" size="small" color="secondary" @click="selectedDriveId = null" />
        </div>

        <div class="flex-grow-1 bg-dark-placeholder iframe-wrapper">
          <VBtn
            icon="tabler-printer"
            variant="flat"
            color="primary"
            size="default"
            class="floating-print-btn"
            title="Stampa documento corrente"
            @click="printDriveFileHidden(selectedDriveId)"
          />

          <iframe
            :src="googleDrivePreviewUrl"
            width="100%"
            height="100%"
            frameborder="0"
            allow="autoplay"
            class="absolute-iframe"
          ></iframe>
        </div>
      </VCard>
    </VCol>
  </VRow>

  <VDialog v-model="commessaDialog" max-width="700px" overlay-opacity="0.2">
    <VCard variant="flat" class="border pa-4 rounded-xl">
      <VCardTitle class="text-h6 font-weight-bold px-0 pt-0 d-flex align-center">
        <VIcon icon="tabler-info-circle" class="mr-2 text-primary" size="22" />
        Dettagli Commessa
        <VSpacer />
        <VBtn icon="tabler-x" variant="text" density="comfortable" size="small" color="secondary" @click="commessaDialog = false" />
      </VCardTitle>

      <VCardText class="px-0 py-3">
        <VProgressLinear v-if="isLoadingCommessa" indeterminate color="primary" class="mb-4" />

        <template v-if="commessaDetails && !isLoadingCommessa">
          <div class="d-flex gap-4 mb-4 flex-wrap">
            <div>
              <p class="text-xs text-muted mb-0">Commessa</p>
              <p class="text-sm font-weight-bold mb-0">{{ commessaDetails.commessa }}</p>
            </div>
            <div v-if="commessaDetails.order">
              <p class="text-xs text-muted mb-0">Revisione</p>
              <p class="text-sm font-weight-bold mb-0">{{ commessaDetails.order.revisione || '—' }}</p>
            </div>
            <div v-if="commessaDetails.order">
              <p class="text-xs text-muted mb-0">Stato</p>
              <p class="text-sm font-weight-bold mb-0">{{ commessaDetails.order.stato || '—' }}</p>
            </div>
            <div v-if="commessaDetails.order?.data_approvazione">
              <p class="text-xs text-muted mb-0">Data Approvazione</p>
              <p class="text-sm font-weight-bold mb-0">{{ commessaDetails.order.data_approvazione }}</p>
            </div>
          </div>

          <div v-if="commessaDetails.commessa_file" class="mb-3">
            <p class="text-xs text-muted mb-1">File Commessa</p>
            <div class="d-flex align-center gap-2">
              <VIcon icon="tabler-file-text" size="16" class="text-muted" />
              <span class="text-sm">{{ commessaDetails.commessa_file.nome_file }}</span>
              <VIcon
                v-if="can(DefineAbilities.document_quality_create.action, DefineAbilities.document_quality_create.subject)"
                icon="tabler-writing"
                size="16"
                class="text-muted cursor-pointer"
                title="Apri file"
                @click="userOpenFile(commessaDetails.commessa_file.id_file_drive, commessaDetails.commessa_file.nome_file)"
              />
            </div>
          </div>

          <div v-if="commessaDetails.last_revision" class="mb-3">
            <p class="text-xs text-muted mb-1">Ultima Revisione</p>
            <div class="d-flex align-center gap-2">
              <VIcon icon="tabler-file-text" size="16" class="text-muted" />
              <span class="text-sm">{{ commessaDetails.last_revision.nome_file }}</span>
              <span class="text-xs text-muted">{{ commessaDetails.last_revision.created_at }}</span>
              <VIcon
                v-if="can(DefineAbilities.document_quality_create.action, DefineAbilities.document_quality_create.subject)"
                icon="tabler-writing"
                size="16"
                class="text-muted cursor-pointer"
                title="Apri file"
                @click="userOpenFile(commessaDetails.last_revision.id_file_drive, commessaDetails.last_revision.nome_file)"
              />
            </div>
          </div>

          <VDivider class="my-3" />

          <p class="text-xs text-muted mb-2">Tutti i documenti QT</p>
          <VList density="compact" class="py-0">
            <VListItem
              v-for="doc in commessaDetails.documents"
              :key="doc.id"
              class="px-0"
            >
              <template #prepend>
                <VIcon icon="tabler-file-text" size="16" class="text-muted mr-2" />
              </template>
              <VListItemTitle class="text-sm">{{ doc.nome_file }}</VListItemTitle>
              <VListItemSubtitle class="text-xs">
                <VChip :color="doc.tipologia === 1 ? 'primary' : doc.tipologia === 3 ? 'warning' : 'info'" variant="tonal" size="x-small" class="mr-1">{{ doc.tipologia_label }}</VChip>
                {{ doc.created_at }}
              </VListItemSubtitle>
              <template #append>
                <VIcon
                  v-if="can(DefineAbilities.document_quality_create.action, DefineAbilities.document_quality_create.subject)"
                  icon="tabler-writing"
                  size="16"
                  class="text-muted cursor-pointer"
                  title="Apri file"
                  @click="userOpenFile(doc.id, doc.nome_file)"
                />
              </template>
            </VListItem>
          </VList>

          <div v-if="commessaDetails.documents?.length === 0" class="text-sm text-muted text-center py-4">
            Nessun documento QT trovato per questa commessa.
          </div>
        </template>
      </VCardText>
    </VCard>
  </VDialog>

  <VDialog v-model="pendingDialog" max-width="720px" overlay-opacity="0.2">
    <VCard variant="flat" class="border pa-4 rounded-xl">
      <VCardTitle class="text-h6 font-weight-bold px-0 pt-0 d-flex align-center">
        <VIcon icon="tabler-file-alert" class="mr-2 text-warning" size="22" />
        File in Pending su Drive
        <VSpacer />
        <VBtn
          icon="tabler-refresh"
          variant="text"
          density="comfortable"
          size="small"
          color="secondary"
          :loading="pendingLoading"
          title="Ricarica lista"
          @click="loadPendingFiles"
        />
        <VBtn icon="tabler-x" variant="text" density="comfortable" size="small" color="secondary" @click="pendingDialog = false" />
      </VCardTitle>

      <VCardText class="px-0 py-3">
        <VProgressLinear v-if="pendingLoading" indeterminate color="primary" class="mb-4" />

        <VTabs v-model="pendingTab" density="compact" color="primary" class="mb-4">
          <VTab value="missing_workflow">
            <VIcon icon="tabler-briefcase" size="16" class="mr-1" />
            Commessa mancante
            <VChip size="x-small" variant="tonal" color="warning" class="ml-2">{{ pendingFiles.missing_workflow.length }}</VChip>
          </VTab>
          <VTab value="not_recognized">
            <VIcon icon="tabler-file-unknown" size="16" class="mr-1" />
            Non riconosciuti
            <VChip size="x-small" variant="tonal" color="error" class="ml-2">{{ pendingFiles.not_recognized.length }}</VChip>
          </VTab>
        </VTabs>

        <VWindow v-model="pendingTab">
          <VWindowItem value="missing_workflow">
            <p class="text-xs text-muted mb-3">
              DDT riconosciuti ma la commessa non esisteva al momento dell'elaborazione.
              Quando la spunta è verde la commessa è stata creata e il file può essere rilanciato.
            </p>
            <div v-if="pendingFiles.missing_workflow.length > 0" class="d-flex justify-end mb-2">
              <VBtn
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-player-play"
                :loading="isRetryingAll"
                @click="retryAllPending('missing_workflow')"
              >
                Rilancia tutti
              </VBtn>
            </div>
            <VList density="compact" class="py-0 pending-list">
              <VListItem v-for="file in pendingFiles.missing_workflow" :key="file.path" class="px-0">
                <template #prepend>
                  <VIcon icon="tabler-file-text" size="16" class="text-muted mr-2" />
                </template>
                <VListItemTitle class="text-sm">{{ file.name }}</VListItemTitle>
                <VListItemSubtitle class="text-xs">
                  DDT {{ file.ddt }}
                  <span v-if="file.commessa"> · Commessa {{ file.commessa }}</span>
                </VListItemSubtitle>
                <template #append>
                  <VChip
                    v-if="file.already_processed"
                    size="x-small"
                    variant="tonal"
                    color="info"
                    class="mr-2"
                    title="Questo DDT risulta già registrato come documento: il rilancio lo sostituirebbe"
                  >
                    <VIcon icon="tabler-file-check" size="12" class="mr-1" />
                    Già registrato
                  </VChip>
                  <VChip
                    v-else-if="file.commessa_ready === true"
                    size="x-small"
                    variant="tonal"
                    color="success"
                    class="mr-2"
                    title="La commessa esiste: il file può essere processato"
                  >
                    <VIcon icon="tabler-check" size="12" class="mr-1" />
                    Pronto
                  </VChip>
                  <VChip
                    v-else-if="file.commessa_ready === false"
                    size="x-small"
                    variant="tonal"
                    color="warning"
                    class="mr-2"
                    title="La commessa non è ancora stata creata"
                  >
                    <VIcon icon="tabler-clock" size="12" class="mr-1" />
                    In attesa
                  </VChip>
                  <VChip
                    v-else
                    size="x-small"
                    variant="tonal"
                    color="secondary"
                    class="mr-2"
                    title="Commessa non determinabile dal nome file"
                  >
                    <VIcon icon="tabler-question-mark" size="12" class="mr-1" />
                    Sconosciuta
                  </VChip>
                  <VBtn
                    size="x-small"
                    variant="tonal"
                    :color="file.commessa_ready === true ? 'success' : 'warning'"
                    prepend-icon="tabler-refresh"
                    :loading="retryingPaths.includes(file.path)"
                    :disabled="isRetryingAll"
                    @click="retryPendingFile(file, 'missing_workflow')"
                  >
                    Rilancia
                  </VBtn>
                </template>
              </VListItem>
            </VList>
            <div v-if="pendingFiles.missing_workflow.length === 0" class="text-sm text-muted text-center py-4">
              Nessun file in attesa di commessa.
            </div>
          </VWindowItem>

          <VWindowItem value="not_recognized">
            <p class="text-xs text-muted mb-3">
              File scartati dall'analisi automatica (nessun DDT valido trovato).
              Il rilancio li rimette in coda per una nuova analisi.
            </p>
            <div v-if="pendingFiles.not_recognized.length > 0" class="d-flex justify-end mb-2">
              <VBtn
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-player-play"
                :loading="isRetryingAll"
                @click="retryAllPending('not_recognized')"
              >
                Rilancia tutti
              </VBtn>
            </div>
            <VList density="compact" class="py-0 pending-list">
              <VListItem v-for="file in pendingFiles.not_recognized" :key="file.path" class="px-0">
                <template #prepend>
                  <VIcon icon="tabler-file-unknown" size="16" class="text-muted mr-2" />
                </template>
                <VListItemTitle class="text-sm">{{ file.name }}</VListItemTitle>
                <template #append>
                  <VBtn
                    size="x-small"
                    variant="tonal"
                    color="error"
                    prepend-icon="tabler-refresh"
                    :loading="retryingPaths.includes(file.path)"
                    :disabled="isRetryingAll"
                    @click="retryPendingFile(file, 'not_recognized')"
                  >
                    Rilancia
                  </VBtn>
                </template>
              </VListItem>
            </VList>
            <div v-if="pendingFiles.not_recognized.length === 0" class="text-sm text-muted text-center py-4">
              Nessun file non riconosciuto.
            </div>
          </VWindowItem>
        </VWindow>
      </VCardText>
    </VCard>
  </VDialog>

  <VDialog v-model="dialogs.approve" max-width="400px" overlay-opacity="0.2">
    <VCard variant="flat" class="border pa-4 rounded-xl">
      <VCardTitle class="text-h6 font-weight-bold px-0 pt-0">Avanzamento Fase</VCardTitle>
      <VCardText class="px-0 py-3 text-sm text-medium-emphasis">
        Vuoi promuovere la pratica alla fase successiva del controllo qualità?
      </VCardText>
      <VCardActions class="px-0 pb-0 pt-2">
        <VSpacer />
        <VBtn color="secondary" variant="text" size="small" @click="dialogs.approve = false">Annulla</VBtn>
        <VBtn color="primary" variant="flat" size="small" :loading="isLoading" class="rounded-lg" @click="confirmApprove">Conferma</VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.app-quality-container {
  background-color: rgb(var(--v-theme-background));
  min-height: 100vh;
}
.transition-all { transition: all 0.35s cubic-bezier(0.4, 0, 0.2, 1); }
.border { border: 1px solid rgba(var(--v-theme-on-surface), 0.08) !important; box-shadow: none !important; border-radius: 12px !important; }
.filter-card { background-color: rgb(var(--v-theme-surface)) !important; }
.table-card { background-color: rgb(var(--v-theme-surface)) !important; }

.premium-table :deep(th) {
  background-color: rgba(var(--v-theme-on-surface), 0.02) !important;
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.08) !important;
  height: 44px !important;
}
.premium-table :deep(th .v-data-table-header__content) {
  color: rgb(var(--v-theme-text-secondary)) !important;
  font-weight: 600 !important;
  font-size: 12px;
}
.premium-table :deep(td) {
  height: 54px !important;
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.04) !important;
}

.file-link-wrapper { color: rgb(var(--v-theme-on-surface)); transition: color 0.2s ease; }
.file-text { font-weight: 500; }
.open-indicator { opacity: 0; transition: opacity 0.2s ease; }
.file-link-wrapper:hover .file-text { color: rgb(var(--v-theme-primary)); }
.file-link-wrapper:hover .open-indicator { opacity: 1; color: rgb(var(--v-theme-primary)); }

.text-active-preview .file-text { color: rgb(var(--v-theme-primary)) !important; font-weight: 600; }
.text-active-preview .open-indicator { opacity: 1 !important; color: rgb(var(--v-theme-primary)) !important; }

.preview-sidebar-column { height: calc(100vh - 120px); position: sticky; top: 85px; }
.preview-container-card { height: 100%; background-color: rgb(var(--v-theme-surface)) !important; }
.bg-light-translucent { background-color: rgba(var(--v-theme-on-surface), 0.01) !important; }
.bg-dark-placeholder { background-color: #1e1e1e; }
.absolute-iframe { position: absolute; top: 0; left: 0; width: 100%; height: 100%; border-radius: 0 0 11px 11px; z-index: 1; }

.iframe-wrapper {
  position: relative;
  width: 100%;
  height: 100%;
}
.floating-print-btn {
  position: absolute;
  top: 16px;
  right: 16px;
  z-index: 10;
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.2) !important;
  border-radius: 8px !important;
  opacity: 0.85;
  transition: opacity 0.2s ease, transform 0.2s ease;
}
.floating-print-btn:hover {
  opacity: 1 !important;
  transform: scale(1.05);
}

.approval-btn {
  border-radius: 6px !important;
  transition: transform 0.2s ease, box-shadow 0.2s ease !important;
  color: #fff !important;
}
.approval-btn:not(:disabled):hover {
  transform: translateY(-1px);
  box-shadow: 0 4px 8px rgba(var(--v-theme-success), 0.3) !important;
}
.approved-done {
  background-color: rgba(var(--v-theme-on-surface), 0.04) !important;
  color: rgba(var(--v-theme-on-surface), 0.26) !important;
}
.pending-list {
  max-height: 340px;
  overflow-y: auto;
}
.shadow-sm {
  box-shadow: 0 2px 4px rgba(0,0,0,0.08) !important;
}

.style-badge { letter-spacing: 0.5px; font-size: 11px !important; height: 24px !important; }
.text-muted { color: rgba(var(--v-theme-on-surface), 0.6) !important; }
.modern-input :deep(.v-field--variant-outlined) { border-radius: 8px !important; --v-field-border-opacity: 0.08; }
.gap-1 { gap: 4px; }
.tracking-tight { letter-spacing: -0.5px; }
</style>
