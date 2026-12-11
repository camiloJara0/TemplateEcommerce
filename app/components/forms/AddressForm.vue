<script setup lang="ts">
import type { AddressPayload, GeoSuggestion, GeoSuggestResponse } from '~/types/commerce'

interface Props {
  action?: (payload: AddressPayload) => Promise<unknown>
  submitLabel?: string
  loading?: boolean
  initial?: Partial<AddressPayload>
  showPrincipal?: boolean
}

const props = withDefaults(defineProps<Props>(), {
  submitLabel: 'Guardar dirección',
  loading: false,
  showPrincipal: true,
  initial: () => ({
    label: '',
    pais: 'Colombia',
    ciudad: '',
    direccion: '',
    codigo_postal: '',
    telefono: '',
    es_principal: false
  })
})

const emit = defineEmits<{
  success: [data: unknown]
  error: [error: unknown]
}>()

const submitLoading = ref(false)
const { request } = useApi()
const { form, visibleErrors, isValid, touch, submit: validate, setForm } = useFormValidation([
  { key: 'label', label: 'Etiqueta', maxLength: 60 },
  { key: 'pais', label: 'País', required: true, minLength: 2, maxLength: 80 },
  { key: 'ciudad', label: 'Ciudad', required: true, minLength: 2, maxLength: 120 },
  { key: 'direccion', label: 'Dirección', required: true, minLength: 5, maxLength: 200 },
  { key: 'codigo_postal', label: 'Código postal', maxLength: 20 },
  { key: 'telefono', label: 'Teléfono', maxLength: 30 }
])

setForm({ ...props.initial })

const sugerencias = ref<GeoSuggestion[]>([])
const cargandoSugerencias = ref(false)
const sugerenciasAbiertas = ref(false)
const sugerenciaActiva = ref(-1)
let secuenciaSugerencias = 0
let temporizadorSugerencias: ReturnType<typeof setTimeout> | undefined

watch(() => String(form.value.direccion ?? ''), (valor) => {
  const consulta = valor.trim()
  clearTimeout(temporizadorSugerencias)
  if (consulta.length < 3) {
    sugerencias.value = []
    sugerenciasAbiertas.value = false
    cargandoSugerencias.value = false
    return
  }
  temporizadorSugerencias = setTimeout(() => void buscarSugerencias(consulta), 300)
})

onUnmounted(() => clearTimeout(temporizadorSugerencias))

async function buscarSugerencias(consulta: string) {
  const miSecuencia = ++secuenciaSugerencias
  cargandoSugerencias.value = true
  try {
    const res = await request<GeoSuggestResponse>('/geo/sugerencias', {
      query: {
        q: consulta,
        pais: String(form.value.pais ?? 'Colombia') || 'Colombia'
      },
      silent: true
    })
    if (miSecuencia !== secuenciaSugerencias) return
    sugerencias.value = res.data?.suggestions ?? []
    sugerenciaActiva.value = -1
    sugerenciasAbiertas.value = sugerencias.value.length > 0
  } catch {
    if (miSecuencia === secuenciaSugerencias) {
      sugerencias.value = []
      sugerenciasAbiertas.value = false
    }
  } finally {
    if (miSecuencia === secuenciaSugerencias) cargandoSugerencias.value = false
  }
}

function onTeclado(event: KeyboardEvent) {
  if (!sugerenciasAbiertas.value) return
  if (event.key === 'ArrowDown') {
    event.preventDefault()
    sugerenciaActiva.value = Math.min(sugerenciaActiva.value + 1, sugerencias.value.length - 1)
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    sugerenciaActiva.value = Math.max(sugerenciaActiva.value - 1, 0)
  } else if (event.key === 'Enter') {
    event.preventDefault()
    const elegida = sugerencias.value[sugerenciaActiva.value]
    if (elegida) {
      seleccionar(elegida)
    } else {
      sugerenciasAbiertas.value = false
    }
  } else if (event.key === 'Escape') {
    sugerenciasAbiertas.value = false
  }
}

function onFocoFuera() {
  sugerenciasAbiertas.value = false
}

function seleccionar(sugerencia: GeoSuggestion) {
  if (sugerencia.direccion) form.value.direccion = sugerencia.direccion
  if (sugerencia.ciudad) form.value.ciudad = sugerencia.ciudad
  if (sugerencia.codigo_postal) form.value.codigo_postal = sugerencia.codigo_postal
  sugerenciasAbiertas.value = false
  sugerencias.value = []
  touch('direccion')
}

async function onSubmit() {
  if (!validate()) return
  submitLoading.value = true
  try {
    const payload: AddressPayload = {
      label: form.value.label || undefined,
      pais: String(form.value.pais ?? ''),
      ciudad: String(form.value.ciudad ?? ''),
      direccion: String(form.value.direccion ?? ''),
      codigo_postal: form.value.codigo_postal || undefined,
      telefono: form.value.telefono || undefined,
      es_principal: Boolean(form.value.es_principal)
    }
    const result = props.action ? await props.action(payload) : await payload
    emit('success', result)
  } catch (e) {
    emit('error', e)
  } finally {
    submitLoading.value = false
  }
}

defineExpose({ form, visibleErrors, isValid })
</script>

<template>
  <UForm
    class="space-y-4"
    :state="form"
    @submit.prevent="onSubmit"
  >
    <UiBaseInput
      v-model="form.label"
      label="Etiqueta (ej. Casa, Oficina)"
      placeholder="Etiqueta"
      icon="i-lucide-tag"
      :error="visibleErrors.label || undefined"
      @blur="touch('label')"
    />
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
      <UiBaseInput
        v-model="form.pais"
        label="País"
        required
        :error="visibleErrors.pais || undefined"
        @blur="touch('pais')"
      />
      <UiBaseInput
        v-model="form.ciudad"
        label="Ciudad"
        required
        :error="visibleErrors.ciudad || undefined"
        @blur="touch('ciudad')"
      />
    </div>
    <div
      class="relative"
      @keydown="onTeclado"
      @focusout="onFocoFuera"
    >
      <UiBaseInput
        v-model="form.direccion"
        label="Dirección"
        placeholder="Calle 123 #45-67"
        required
        :error="visibleErrors.direccion || undefined"
        @blur="touch('direccion')"
      />
      <div
        v-if="sugerenciasAbiertas && (cargandoSugerencias || sugerencias.length)"
        role="listbox"
        aria-label="Sugerencias de dirección"
        class="absolute z-30 left-0 right-0 top-full mt-1 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 shadow-lg max-h-64 overflow-y-auto py-1"
      >
        <p
          v-if="cargandoSugerencias"
          class="flex items-center gap-2 px-3 py-2 text-sm text-slate-500"
        >
          <UIcon
            name="i-lucide-loader-circle"
            class="size-4 animate-spin"
          />
          Buscando direcciones…
        </p>
        <ul v-else>
          <li
            v-for="(sugerencia, indice) in sugerencias"
            :key="sugerencia.label"
          >
            <button
              type="button"
              role="option"
              :aria-selected="indice === sugerenciaActiva"
              class="w-full flex items-start gap-2 px-3 py-2 text-left text-sm hover:bg-slate-50 dark:hover:bg-slate-800"
              :class="{ 'bg-slate-100 dark:bg-slate-800': indice === sugerenciaActiva }"
              @mousedown.prevent="seleccionar(sugerencia)"
            >
              <UIcon
                :name="sugerencia.fuente === 'local' ? 'i-lucide-map-pin' : 'i-lucide-globe'"
                class="size-4 mt-0.5 shrink-0 text-slate-400"
              />
              <span class="min-w-0">
                <span class="block truncate font-medium text-slate-700 dark:text-slate-200">{{ sugerencia.label }}</span>
                <span
                  v-if="sugerencia.codigo_postal"
                  class="block text-xs text-slate-400"
                >CP {{ sugerencia.codigo_postal }}</span>
              </span>
            </button>
          </li>
        </ul>
      </div>
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
      <UiBaseInput
        v-model="form.codigo_postal"
        label="Código postal"
        :error="visibleErrors.codigo_postal || undefined"
        @blur="touch('codigo_postal')"
      />
      <UiBaseInput
        v-model="form.telefono"
        label="Teléfono"
        autocomplete="tel"
        :error="visibleErrors.telefono || undefined"
        @blur="touch('telefono')"
      />
    </div>

    <UCheckbox
      v-if="showPrincipal"
      v-model="form.es_principal"
      label="Marcar como dirección principal"
    />

    <slot name="extras" />

    <UiBaseButton
      type="submit"
      block
      size="lg"
      color="primary"
      :label="submitLabel"
      :loading="loading || submitLoading"
      :disabled="!isValid"
      class="rounded-xl mt-2"
    />
  </UForm>
</template>
