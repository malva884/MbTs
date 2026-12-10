<script setup lang="ts">
import { VDataTableServer } from 'vuetify/labs/VDataTable'
import { VForm } from 'vuetify/components/VForm'
import { onMounted, computed } from 'vue'

definePage({
  meta: {
    action: 'list',
    subject: 'Ai-Rules',
  },
})

const itemsPerPage = ref(10)
const loading = ref(true)
const refForm = ref<VForm>()
const totalItems = ref(0)
const sortBy = ref()
const orderBy = ref()
const searchFilter = ref('')
const page = ref(1)
const serverItems = ref<any>([])
const isSnackbarScrollReverseVisible = ref(false)
const message = ref('')
const color = ref('')
const editDialog = ref(false)
const isLoading = ref(false)
const isFormValid = ref(false)

const defaultItem = ref<any>({
  id: '',
  nome: '',
  parole_chiave: '',
  regola: '',
  attiva: true,
  ordine: 0,
})

function new_defaultItem() {
  defaultItem.value = {
    id: '',
    nome: '',
    parole_chiave: '',
    regola: '',
    attiva: true,
    ordine: 0,
  }
}

const editedItem = ref<any>(defaultItem.value)
const editedIndex = ref(-1)

const updateOptions = (options: any) => {
  sortBy.value = options.sortBy[0]?.key
  orderBy.value = options.sortBy[0]?.order
  page.value = options.page
  itemsPerPage.value = options.itemsPerPage

  // eslint-disable-next-line @typescript-eslint/no-use-before-define
  loadItems()
}

const loadItems = async () => {
  loading.value = true

  const { data: resultData } = await useApi<any>(createUrl('/production/ai/rules/list', {
    query: {
      page: page.value,
      itemsPerPage: itemsPerPage.value,
      sortBy: sortBy.value,
      orderBy: orderBy.value,
      search: searchFilter.value,
    },
  }))

  if (resultData.value !== null) {
    serverItems.value = resultData.value.data || (Array.isArray(resultData.value) ? resultData.value : [])
    totalItems.value = resultData.value.total || (Array.isArray(resultData.value) ? resultData.value.length : 0)
  }
  else {
    serverItems.value = []
    totalItems.value = 0
  }
  loading.value = false
}

const headers = computed(() => [
  { title: 'Nome', key: 'nome' },
  { title: 'Termini', key: 'parole_chiave', sortable: false },
  { title: 'Attiva', key: 'attiva', sortable: false },
  { title: 'Ordine', key: 'ordine' },
  { title: 'ACTIONS', key: 'actions', sortable: false },
])

const save = async () => {
  if (editedItem.value.nome && editedItem.value.regola) {
    let path = '/production/ai/rules/store'
    if (editedItem.value.id)
      path = `/production/ai/rules/update/${editedItem.value.id}`

    isLoading.value = true

    const retuenData = await $api(path, {
      method: 'POST',
      body: editedItem.value,
    })

    nextTick(() => {
      refForm.value?.reset()
      refForm.value?.resetValidation()
    })
    message.value = retuenData.message
    color.value = retuenData.color
    isSnackbarScrollReverseVisible.value = true

    isLoading.value = false
    editDialog.value = false
    await loadItems()
  }
}

const toggleItem = async (item: any) => {
  const retuenData = await $api(`/production/ai/rules/update/${item.id}`, {
    method: 'POST',
    body: { ...item, attiva: !item.attiva },
  })

  message.value = retuenData.message
  color.value = retuenData.color
  isSnackbarScrollReverseVisible.value = true
  await loadItems()
}

const newItem = () => {
  new_defaultItem()
  editedIndex.value = -1
  editedItem.value = { ...defaultItem.value }
  editDialog.value = true
}

const close = () => {
  isLoading.value = false
  editDialog.value = false
  editedIndex.value = -1
  refForm.value?.reset()
}

const editItem = (item: object) => {
  editedIndex.value = serverItems.value.indexOf(item)
  editedItem.value = { ...item }
  editDialog.value = true
}

const deleteItem = async (item: any) => {
  if (confirm(`Sei sicuro di voler eliminare la regola "${item.nome}"?`)) {
    const retuenData = await $api(`/production/ai/rules/destroy/${item.id}`, {
      method: 'DELETE',
    })

    message.value = retuenData.message
    color.value = retuenData.color
    isSnackbarScrollReverseVisible.value = true
    await loadItems()
  }
}

onMounted(() => {
  loadItems()
})
</script>

<template>
  <div class="workspace-container w-100 d-flex flex-column pa-4 gap-3">
    <VCard variant="outlined" class="bg-surface border-thin rounded-lg">
      <VCardText class="d-flex align-center justify-space-between flex-wrap py-3 gap-3">
        <div class="d-flex align-center gap-2">
          <VAvatar color="primary" variant="tonal" size="38">
            <VIcon icon="tabler-robot" size="20" />
          </VAvatar>
          <div>
            <div class="text-h6 font-weight-medium">Regole AI</div>
            <div class="text-caption text-medium-emphasis">Istruzioni business iniettate nel prompt dell'assistente AI, modificabili senza deploy</div>
          </div>
        </div>
        <div class="d-flex align-center gap-2">
          <VBtn
            prepend-icon="tabler-plus"
            color="primary"
            variant="flat"
            density="comfortable"
            class="px-3"
            @click="newItem"
          >
            Nuova Regola
          </VBtn>
        </div>
      </VCardText>
      <VDivider />

      <VCardText class="pa-3">
        <VRow class="mb-2">
          <VCol cols="12" sm="4">
            <AppTextField
              v-model="searchFilter"
              label="Cerca"
              placeholder="Nome, termini o testo regola"
              clearable
              clear-icon="tabler-x"
              prepend-inner-icon="tabler-search"
              @keyup.enter="loadItems"
              @click:clear="loadItems"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VDivider />

      <VDataTableServer
        v-model:items-per-page="itemsPerPage"
        :headers="headers"
        :items="serverItems"
        :items-length="totalItems"
        :loading="loading"
        @update:options="updateOptions"
      >
        <template #item.regola="{ item }">
          <span class="text-body-2">{{ item.regola }}</span>
        </template>

        <template #item.attiva="{ item }">
          <VSwitch
            :model-value="item.attiva"
            color="success"
            density="compact"
            hide-details
            inset
            @update:model-value="toggleItem(item)"
          />
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex gap-1">
            <IconBtn
              color="warning"
              @click="editItem(item)"
            >
              <VIcon icon="tabler-edit" />
            </IconBtn>
            <IconBtn
              color="error"
              @click="deleteItem(item)"
            >
              <VIcon icon="tabler-trash" />
            </IconBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <VSnackbar
      v-model="isSnackbarScrollReverseVisible"
      transition="scroll-y-reverse-transition"
      location="top central"
      :color="color"
    >
      {{ message }}
    </VSnackbar>
  </div>

  <VDialog
    v-model="editDialog"
    max-width="800px"
  >
    <AppCardActions
      v-model:loading="isLoading"
      :title="editedItem.id ? 'Modifica Regola' : 'Nuova Regola'"
      no-actions
    >
      <VCard>
        <VCardText>
          <VContainer>
            <VForm
              ref="refForm"
              v-model="isFormValid"
            >
              <VRow>
                <VCol cols="12" sm="8">
                  <AppTextField
                    v-model="editedItem.nome"
                    :rules="[requiredValidator]"
                    label="Nome regola"
                    placeholder="Es. Produzione ottico"
                  />
                </VCol>
                <VCol cols="12" sm="4">
                  <AppTextField
                    v-model="editedItem.ordine"
                    type="number"
                    label="Ordine"
                    placeholder="0"
                  />
                </VCol>
                <VCol cols="12">
                  <AppTextField
                    v-model="editedItem.parole_chiave"
                    label="Termini che attivano la regola"
                    placeholder="Es. ottico, ottici"
                    hint="Separati da virgola: quando la richiesta li contiene, l'AI applica la regola"
                    persistent-hint
                  />
                </VCol>
                <VCol cols="12">
                  <AppTextarea
                    v-model="editedItem.regola"
                    :rules="[requiredValidator]"
                    label="Istruzione per l'AI"
                    placeholder="Es. Per 'produzione ottico' conta SOLO i codici materiale della famiglia OPT-*. Tabella: Dettagli_sugli_ordini su sqlsrv_root_gp."
                    rows="4"
                  />
                </VCol>
                <VCol cols="12">
                  <VSwitch
                    v-model="editedItem.attiva"
                    label="Regola attiva (iniettata nel prompt)"
                    color="success"
                    hide-details
                    inset
                  />
                </VCol>
              </VRow>
            </VForm>
          </VContainer>
        </VCardText>

        <VCardActions>
          <VSpacer />

          <VBtn
            type="reset"
            color="error"
            variant="outlined"
            @click="close"
          >
            Annulla
          </VBtn>

          <VBtn
            type="submit"
            color="success"
            variant="elevated"
            @click="save"
          >
            Salva
          </VBtn>
        </VCardActions>
      </VCard>
    </AppCardActions>
  </VDialog>
</template>
