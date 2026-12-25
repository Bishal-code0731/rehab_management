<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 class="page-title">Admission history</h1>
        <p class="page-sub">Every admission and returning treatment, newest first · {{ meta.total ?? '…' }} entr{{ meta.total === 1 ? 'y' : 'ies' }}</p>
      </div>
      <router-link v-if="auth.can('patients.manage')" to="/patients/new"><Button label="New patient registration" icon="pi pi-plus" /></router-link>
    </div>

    <div class="card">
      <form class="p-4 grid gap-3 md:grid-cols-[1fr_180px_180px_auto_auto] items-center border-b border-slate-100" @submit.prevent="load(1)">
        <IconField>
          <InputIcon class="pi pi-search" />
          <InputText v-model="filters.q" placeholder="Search patient name, code or phone" aria-label="Search admissions" />
        </IconField>
        <Select v-model="filters.program" :options="programOptions" optionLabel="l" optionValue="v" placeholder="Any programme" showClear aria-label="Programme" />
        <Select v-model="filters.status" :options="statusOptions" optionLabel="l" optionValue="v" placeholder="Any status" showClear aria-label="Status" />
        <Button type="submit" label="Filter" icon="pi pi-filter" :loading="loading" />
        <Button type="button" label="Reset" icon="pi pi-filter-slash" severity="secondary" text :disabled="!hasFilters" @click="reset" />
      </form>

      <DataTable :value="rows" :loading="loading" lazy paginator :first="((meta.current_page || 1) - 1) * (meta.per_page || 15)" :rows="meta.per_page || 15"
        :totalRecords="meta.total || 0" @page="(e) => load(e.page + 1)" rowHover scrollable dataKey="id">
        <template #empty><EmptyState icon="pi-history" title="No admissions found" :text="hasFilters ? 'Try different filters.' : 'Admissions appear here when patients are registered.'" /></template>
        <Column header="Patient ID" style="min-width: 110px"><template #body="{ data }"><code class="text-xs">{{ data.patient_code }}</code></template></Column>
        <Column header="Patient name" style="min-width: 190px">
          <template #body="{ data }">
            <router-link :to="`/patients/${data.patient_id}`" class="flex items-center gap-2.5 group">
              <img v-if="data.photo_url" :src="data.photo_url" alt="" class="w-8 h-9 rounded-lg object-cover border border-slate-200" loading="lazy" />
              <div v-else class="w-8 h-9 rounded-lg bg-teal-50 text-teal-700 grid place-items-center text-[11px] font-semibold" aria-hidden="true">{{ initials(data.full_name) }}</div>
              <span class="font-medium text-slate-800 group-hover:text-teal-700">{{ data.full_name }}</span>
            </router-link>
          </template>
        </Column>
        <Column header="Treatment" style="min-width: 110px">
          <template #body="{ data }"><div class="font-medium">#{{ data.treatment_number }}</div><Tag :value="data.treatment_number === 1 ? 'New' : 'Returning'" :severity="data.treatment_number === 1 ? 'info' : 'warn'" /></template>
        </Column>
        <Column header="Admission date" style="min-width: 160px"><template #body="{ data }"><span class="text-sm">{{ dual(data.admission_date) }}</span></template></Column>
        <Column header="Program" style="min-width: 120px"><template #body="{ data }"><span class="text-sm">{{ programLabel(data) }}</span></template></Column>
        <Column header="Status / track" style="min-width: 130px">
          <template #body="{ data }"><div class="flex flex-col items-start gap-1"><Tag :value="label(data.status)" :severity="data.status === 'in_treatment' ? 'success' : 'secondary'" /><Tag :value="categoryLabel(data.category)" severity="info" /></div></template>
        </Column>
        <Column header="Expected / discharged" style="min-width: 180px">
          <template #body="{ data }">
            <div class="text-sm">{{ dual(data.discharge_date || data.expected_discharge_date) }}</div>
            <div class="text-xs text-slate-500">{{ data.discharge_date ? 'Discharged' : 'Expected' }}</div>
          </template>
        </Column>
        <Column header="Assigned staff" style="min-width: 130px"><template #body="{ data }"><span class="text-sm">{{ data.assigned_staff || '—' }}</span></template></Column>
        <Column header="Remarks" style="min-width: 180px">
          <template #body="{ data }"><span class="text-sm whitespace-pre-line">{{ data.remarks || '—' }}</span><div v-if="data.recorded_by" class="text-xs text-slate-400">Recorded by {{ data.recorded_by }}</div></template>
        </Column>
      </DataTable>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import Button from 'primevue/button'
import DataTable from 'primevue/datatable'
import Column from 'primevue/column'
import Tag from 'primevue/tag'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import { useToast } from 'primevue/usetoast'
import EmptyState from '@/components/EmptyState.vue'
import { usePageMemory } from '@/utils/nav'
import http from '@/api/http'
import { useAuth } from '@/stores/auth'
import { dual, initials, label } from '@/utils/format'

const auth = useAuth(); const toast = useToast()
const filters = reactive({ q: '', program: null, status: null })
const rows = ref([]); const meta = ref({}); const loading = ref(false); const options = ref({})
const statusOptions = [{ l: 'In treatment', v: 'in_treatment' }, { l: 'Discharged', v: 'discharged' }]
const programOptions = computed(() => Object.entries(options.value.programs || { four_months: 'Four Month', six_months: 'Six Month', one_year: 'One Year', custom: 'Custom' }).map(([v, l]) => ({ v, l })))
const programLabel = (a) => (a.program === 'custom' ? `Custom (${a.custom_days || '?'} days)` : (options.value.programs || {})[a.program] || label(a.program))
const categoryLabel = (c) => (options.value.categories || {})[c] || label(c)
const hasFilters = computed(() => !!(filters.q || filters.program || filters.status))

const saved = usePageMemory('admissions', () => ({ ...filters, page: meta.value?.current_page }), ({ page, ...f }) => Object.assign(filters, f))
let seq = 0 // only the newest answer is shown when searches overlap
async function load(page = 1) {
  loading.value = true; const my = ++seq
  try {
    const r = await http.get('/admissions', { params: { page, q: filters.q.trim() || undefined, program: filters.program || undefined, status: filters.status || undefined } }); if (my !== seq) return
    rows.value = r.data; meta.value = r.meta || {}
  } catch (e) {
    toast.add({ severity: 'error', summary: 'Could not load admissions', detail: e.message, life: 5000 })
  } finally { if (my === seq) loading.value = false }
}
function reset() { Object.assign(filters, { q: '', program: null, status: null }); load(1) }

onMounted(() => {
  http.get('/patients/options').then((r) => (options.value = r.data)).catch(() => {})
  load(saved.page || 1)
})
</script>
