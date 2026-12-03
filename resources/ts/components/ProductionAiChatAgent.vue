<script setup lang="ts">
import { ref, nextTick, computed } from 'vue'
import { $api } from '@/utils/api'
import MarkdownIt from 'markdown-it'

const md = new MarkdownIt({
  html: false,
  breaks: true,
  linkify: true,
})

interface Step {
  iteration?: number
  tool: string
  arguments: Record<string, any>
  timestamp?: string
  result_summary?: string
  status?: 'running' | 'completed' | 'error'
}

interface Message {
  role: 'user' | 'model'
  text: string
  steps?: Step[]
  timestamp: string
}

const isOpen = ref(false)
const isExpanded = ref(false)
const userInput = ref('')
const isLoading = ref(false)
const messages = ref<Message[]>([
  {
    role: 'model',
    text: "Ciao! Sono il tuo assistente AI per la produzione e il MES. Posso interrogare in tempo reale ordini GP, avanzamenti di produzione, telemetrie macchine 4.0 e DDT di spedizione. Cosa vorresti analizzare o confrontare?",
    timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
  },
])

const chatBodyRef = ref<HTMLElement | null>(null)

const toggleChat = () => {
  isOpen.value = !isOpen.value
  if (isOpen.value) {
    scrollToBottom()
  }
}

const toggleExpand = () => {
  isExpanded.value = !isExpanded.value
}

const scrollToBottom = async () => {
  await nextTick()
  if (chatBodyRef.value) {
    chatBodyRef.value.scrollTop = chatBodyRef.value.scrollHeight
  }
}

const renderMarkdown = (text: string) => {
  return md.render(text || '')
}

const formatToolArgs = (args: Record<string, any>) => {
  try {
    return JSON.stringify(args)
  } catch {
    return ''
  }
}

const toolIcon = (toolName: string) => {
  switch (toolName) {
    case 'cerca_ordini_e_commesse':
    case 'get_dettaglio_ordine':
      return 'tabler-file-search'
    case 'riassunto_produzione_periodo':
      return 'tabler-chart-bar'
    case 'telemetria_macchine_e_velocita':
      return 'tabler-gauge'
    case 'cerca_spedizioni_e_ddt':
      return 'tabler-truck-delivery'
    case 'query_sql_readonly':
      return 'tabler-database'
    default:
      return 'tabler-tool'
  }
}

const quickPrompt = (prompt: string) => {
  userInput.value = prompt
  sendMessage()
}

const sendMessage = async () => {
  const query = userInput.value.trim()
  if (!query || isLoading.value) return

  const userTime = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
  messages.value.push({
    role: 'user',
    text: query,
    timestamp: userTime,
  })

  userInput.value = ''
  isLoading.value = true
  scrollToBottom()

  // Creazione messaggio segnaposto del modello
  const modelMessageIndex = messages.value.length
  messages.value.push({
    role: 'model',
    text: '',
    steps: [],
    timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
  })

  try {
    // Cronologia da inviare all'agente (escludendo il messaggio appena aggiunto)
    const historyPayload = messages.value.slice(0, modelMessageIndex - 1).map(m => ({
      role: m.role,
      content: m.text,
    }))

    const response = await $api('/production/ai/agent/message', {
      method: 'POST',
      body: {
        message: query,
        history: historyPayload,
      },
    })

    messages.value[modelMessageIndex].text = response.reply || 'Nessuna risposta generata.'
    messages.value[modelMessageIndex].steps = response.steps || []
  } catch (err: any) {
    console.error('Errore chiamata chat agente:', err)
    messages.value[modelMessageIndex].text = "Si è verificato un errore durante la comunicazione con l'assistente. Riprova tra poco."
  } finally {
    isLoading.value = false
    scrollToBottom()
  }
}
</script>

<template>
  <div class="production-ai-floating-container">
    <!-- Floating Trigger Button -->
    <VBtn
      v-if="!isOpen"
      color="primary"
      icon
      size="x-large"
      elevation="8"
      class="chat-trigger-btn"
      @click="toggleChat"
    >
      <VIcon icon="tabler-sparkles" size="28" />
      <VTooltip activator="parent" location="start">
        Assistente AI Produzione & Dati
      </VTooltip>
    </VBtn>

    <!-- Chat Window -->
    <VCard
      v-if="isOpen"
      elevation="16"
      class="chat-card d-flex flex-column"
      :class="{ 'chat-card-expanded': isExpanded }"
    >
      <!-- Header -->
      <VCardTitle class="d-flex align-center justify-space-between py-3 px-4 bg-primary text-white">
        <div class="d-flex align-center gap-2">
          <VAvatar size="34" color="white" variant="tonal" class="text-white">
            <VIcon icon="tabler-sparkles" size="20" />
          </VAvatar>
          <div>
            <div class="text-subtitle-1 font-weight-bold leading-tight">Agente AI Produzione</div>
            <div class="text-caption text-white text-opacity-75">Gemini ReAct • Dati GP & MES</div>
          </div>
        </div>

        <div class="d-flex align-center gap-1">
          <VBtn
            icon
            size="small"
            variant="text"
            color="white"
            @click="toggleExpand"
          >
            <VIcon :icon="isExpanded ? 'tabler-minimize' : 'tabler-maximize'" size="18" />
          </VBtn>
          <VBtn
            icon
            size="small"
            variant="text"
            color="white"
            @click="toggleChat"
          >
            <VIcon icon="tabler-x" size="18" />
          </VBtn>
        </div>
      </VCardTitle>

      <!-- Quick prompts pill bar -->
      <div class="quick-prompts-bar px-3 py-2 border-b d-flex gap-2 overflow-x-auto">
        <VChip
          size="small"
          variant="tonal"
          color="primary"
          class="cursor-pointer flex-shrink-0"
          @click="quickPrompt('Mostrami il riassunto della produzione di questa settimana')"
        >
          📊 Produzione settimana
        </VChip>
        <VChip
          size="small"
          variant="tonal"
          color="info"
          class="cursor-pointer flex-shrink-0"
          @click="quickPrompt('Controlla la velocità media registrata per le macchine oggi')"
        >
          ⚡ Velocità macchine
        </VChip>
        <VChip
          size="small"
          variant="tonal"
          color="warning"
          class="cursor-pointer flex-shrink-0"
          @click="quickPrompt('Cerca le ultime spedizioni DDT effettuate')"
        >
          🚚 Ultime spedizioni
        </VChip>
      </div>

      <!-- Messages Body -->
      <div ref="chatBodyRef" class="chat-messages-body flex-grow-1 p-4 overflow-y-auto">
        <div
          v-for="(msg, index) in messages"
          :key="index"
          class="message-row mb-4 d-flex"
          :class="msg.role === 'user' ? 'justify-end' : 'justify-start'"
        >
          <!-- Assistant Avatar -->
          <VAvatar
            v-if="msg.role === 'model'"
            size="32"
            color="primary"
            variant="tonal"
            class="me-2 mt-1 flex-shrink-0"
          >
            <VIcon icon="tabler-sparkles" size="18" />
          </VAvatar>

          <div
            class="message-bubble"
            :class="msg.role === 'user' ? 'user-bubble' : 'model-bubble'"
          >
            <!-- Visore Step / Tool in stile Windsurf -->
            <div
              v-if="msg.steps && msg.steps.length > 0"
              class="steps-container mb-3"
            >
              <div class="text-caption font-weight-bold text-disabled mb-1 d-flex align-center gap-1">
                <VIcon icon="tabler-terminal-2" size="14" />
                STRUMENTI DI ANALISI ESEGUITI ({{ msg.steps.length }})
              </div>

              <div
                v-for="(step, sIdx) in msg.steps"
                :key="sIdx"
                class="step-item p-2 mb-1 rounded border text-caption"
              >
                <div class="d-flex align-center justify-space-between">
                  <div class="d-flex align-center gap-1 font-weight-medium text-primary">
                    <VIcon :icon="toolIcon(step.tool)" size="15" />
                    <span>{{ step.tool }}</span>
                  </div>
                  <VChip size="x-small" color="success" variant="tonal">Completato</VChip>
                </div>
                <div v-if="step.arguments && Object.keys(step.arguments).length" class="text-disabled font-monospace mt-1 text-truncate">
                  args: {{ formatToolArgs(step.arguments) }}
                </div>
                <div v-if="step.result_summary" class="text-info mt-1">
                  ↳ {{ step.result_summary }}
                </div>
              </div>
            </div>

            <!-- Testo risposta / Markdown -->
            <div
              v-if="msg.text"
              class="markdown-content"
              v-html="renderMarkdown(msg.text)"
            />

            <!-- In progress spinner if waiting -->
            <div v-else-if="isLoading && index === messages.length - 1" class="d-flex align-center gap-2 py-2 text-disabled">
              <VProgressCircular indeterminate size="18" width="2" color="primary" />
              <span>L'agente sta analizzando i dati e interrogando il DB...</span>
            </div>

            <div class="text-end text-caption text-disabled mt-1">
              {{ msg.timestamp }}
            </div>
          </div>
        </div>
      </div>

      <!-- Input Footer -->
      <VCardActions class="p-3 border-t bg-surface">
        <VTextField
          v-model="userInput"
          placeholder="Chiedi dati di produzione, ordini, velocità o DDT..."
          density="comfortable"
          variant="outlined"
          hide-details
          :disabled="isLoading"
          class="flex-grow-1"
          @keydown.enter="sendMessage"
        >
          <template #append-inner>
            <VBtn
              color="primary"
              icon
              size="small"
              variant="flat"
              :disabled="!userInput.trim() || isLoading"
              @click="sendMessage"
            >
              <VIcon icon="tabler-send" size="16" />
            </VBtn>
          </template>
        </VTextField>
      </VCardActions>
    </VCard>
  </div>
</template>

<style scoped lang="scss">
.production-ai-floating-container {
  position: fixed;
  bottom: 24px;
  right: 24px;
  z-index: 9999;
}

.chat-trigger-btn {
  border-radius: 50%;
  box-shadow: 0 4px 14px rgba(var(--v-theme-primary), 0.4);
  transition: transform 0.2s ease;

  &:hover {
    transform: scale(1.08);
  }
}

.chat-card {
  width: 440px;
  height: 600px;
  max-width: calc(100vw - 32px);
  max-height: calc(100vh - 48px);
  border-radius: 12px;
  overflow: hidden;
  transition: all 0.25s ease;
  box-shadow: 0 8px 32px rgba(0, 0, 0, 0.2) !important;
}

.chat-card-expanded {
  width: 780px;
  height: 85vh;
}

.chat-messages-body {
  padding: 16px;
  background-color: rgba(var(--v-theme-surface), 0.6);
}

.message-bubble {
  max-width: 85%;
  padding: 12px 14px;
  border-radius: 12px;
  font-size: 0.9rem;
  line-height: 1.45;
}

.user-bubble {
  background-color: rgb(var(--v-theme-primary));
  color: white;
  border-bottom-right-radius: 2px;

  // Elementi markdown dentro la bolla primary: tutto in tonalità bianche
  .markdown-content {
    :deep(code) {
      background: rgba(255, 255, 255, 0.22);
      color: #fff;
    }

    :deep(pre) {
      background: rgba(255, 255, 255, 0.12);
      border-color: rgba(255, 255, 255, 0.25);
    }

    :deep(a) {
      color: #fff;
      text-decoration: underline;
    }

    :deep(blockquote) {
      border-inline-start-color: rgba(255, 255, 255, 0.45);
    }

    :deep(table) {
      th, td {
        border-color: rgba(255, 255, 255, 0.3);
      }
      th {
        background: rgba(255, 255, 255, 0.15);
      }
    }
  }

  .text-disabled {
    color: rgba(255, 255, 255, 0.75) !important;
  }
}

.model-bubble {
  background-color: rgba(var(--v-theme-on-surface), 0.05);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.1);
  border-bottom-left-radius: 2px;
}

.steps-container {
  background: rgba(var(--v-theme-on-surface), 0.03);
  padding: 8px;
  border-radius: 6px;
  border-left: 3px solid rgb(var(--v-theme-primary));
}

.step-item {
  background: rgba(var(--v-theme-surface), 0.9);
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
}

.quick-prompts-bar {
  background: rgba(var(--v-theme-surface), 0.95);
  white-space: nowrap;
}

.markdown-content {
  :deep(p) {
    margin-bottom: 8px;
    &:last-child {
      margin-bottom: 0;
    }
  }

  :deep(table) {
    width: 100%;
    border-collapse: collapse;
    margin: 8px 0;
    font-size: 0.82rem;

    th, td {
      border: 1px solid rgba(var(--v-theme-on-surface), 0.15);
      padding: 6px 8px;
      text-align: left;
    }

    th {
      background: rgba(var(--v-theme-on-surface), 0.06);
      font-weight: 600;
    }
  }

  :deep(ul), :deep(ol) {
    padding-left: 20px;
    margin-bottom: 8px;
  }

  :deep(code) {
    // Sovrascrive il rosa globale --v-code-color: leggibile su entrambi i temi
    background: rgba(var(--v-theme-on-surface), 0.1);
    color: rgb(var(--v-theme-on-surface));
    padding: 2px 4px;
    border-radius: 4px;
    font-size: 0.85em;
    font-weight: 500;
  }

  :deep(pre) {
    background: rgba(var(--v-theme-on-surface), 0.06);
    border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
    border-radius: 8px;
    padding: 10px 12px;
    overflow-x: auto;
    margin: 8px 0;

    code {
      background: none;
      padding: 0;
      font-weight: 400;
    }
  }

  :deep(a) {
    color: rgb(var(--v-theme-primary));
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }
  }

  :deep(blockquote) {
    border-inline-start: 3px solid rgba(var(--v-theme-on-surface), 0.25);
    padding-inline-start: 10px;
    margin: 8px 0;
    opacity: 0.85;
  }

  :deep(hr) {
    border: none;
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.12);
    margin: 10px 0;
  }

  :deep(mark) {
    background: rgba(var(--v-theme-warning), 0.35);
    color: rgb(var(--v-theme-on-surface));
    padding: 1px 3px;
    border-radius: 3px;
  }
}
</style>
