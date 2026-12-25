<template>
  <div class="patient-print-page space-y-4">
    <div class="no-print flex flex-wrap items-center justify-between gap-3 max-w-[210mm] mx-auto">
      <BackLink :to="`/patients/${route.params.id}`"><Button label="Back to patient" icon="pi pi-arrow-left" severity="secondary" text tabindex="-1" /></BackLink>
      <div class="flex flex-wrap items-center gap-2">
        <SelectButton v-model="lang" :options="[{ v: 'ne', l: 'नेपाली' }, { v: 'en', l: 'English' }]" optionLabel="l" optionValue="v" :allowEmpty="false" aria-label="Form language" />
        <Button label="Download PDF" icon="pi pi-download" severity="secondary" outlined :disabled="!a" @click="download" />
        <Button label="Print A4" icon="pi pi-print" :disabled="!a" @click="print" />
      </div>
    </div>
    <p v-if="hint" class="no-print max-w-[210mm] mx-auto text-xs text-slate-600 bg-amber-50 ring-1 ring-amber-200 rounded-lg px-3 py-2">
      <i class="pi pi-info-circle mr-1" />In the print window, choose <b>Save as PDF</b> (or "Microsoft Print to PDF") as the printer, then Save.
    </p>

    <p v-if="a && !['completed', 'self_discharge'].includes(a.discharge_type)" class="no-print max-w-[210mm] mx-auto text-xs text-amber-900 bg-amber-50 ring-1 ring-amber-200 rounded-lg px-3 py-2">
      <i class="pi pi-exclamation-triangle mr-1" />This certificate says the patient behaved well and had a positive discharge, but the recorded discharge type is different. Check before you give it out.
    </p>
    <div v-if="loadError" class="card no-print"><EmptyState icon="pi-exclamation-circle" title="Could not load the discharge form" :text="loadError" /></div>
    <div v-else-if="!a" class="max-w-[210mm] mx-auto"><Skeleton height="900px" borderRadius="8px" /></div>

    <article v-else class="print-sheet cert bg-white mx-auto shadow-soft border border-slate-200 text-slate-900" aria-label="Discharge form" translate="no">
      <!-- Letterhead: logo left, rehab details centred -->
      <header class="relative border-b-2 border-slate-800 pb-3 min-h-[22mm]">
        <img v-if="logo" :src="logo" alt="" class="absolute left-0 top-0 w-[22mm] h-[22mm] object-contain" />
        <div class="text-center px-[26mm]">
          <h1 class="text-xl font-bold leading-tight">{{ ne ? (auth.rehab?.name_ne || brandName) : brandName }}</h1>
          <p v-if="auth.rehab?.address" class="text-xs">{{ auth.rehab.address }}</p>
          <p class="text-xs">
            <span v-if="auth.rehab?.phone">{{ ne ? 'फोन' : 'Phone' }}: {{ auth.rehab.phone }}</span>
            <span v-if="auth.rehab?.phone && auth.rehab?.email"> · </span>
            <span v-if="auth.rehab?.email">{{ ne ? 'इमेल' : 'Email' }}: {{ auth.rehab.email }}</span>
          </p>
        </div>
      </header>

      <h2 class="cert-title">{{ ne ? 'डिस्चार्ज फर्म' : 'Discharge Form' }}</h2>
      <div class="flex justify-between text-sm mt-4">
        <div>{{ ne ? 'क्र.सं.' : 'Ref. No.' }}: <b>{{ p.patient_code }}/{{ a.treatment_number }}</b></div>
        <div>{{ ne ? 'मिति' : 'Date' }}: <b>{{ ne ? toNe(adToBs(a.discharge_date)) : `${adToBs(a.discharge_date)} BS (${date(a.discharge_date)})` }}</b></div>
      </div>
      <p class="text-center mt-6 text-sm"><span class="underline">{{ ne ? 'जो जसलाई सरोकार छ ।' : 'To whom it may concern.' }}</span></p>

      <div v-if="ne" class="cert-body">
        <p>यो प्रमाणित गरिन्छ कि श्री <b class="fill">{{ guardianName }}</b> को <b class="fill">{{ patientIs.ne }}</b> नाता पर्ने {{ p.gender === 'female' ? 'सुश्री' : 'श्री' }} <b class="fill">{{ p.full_name }}</b> लाई
          मिति <b class="fill">{{ toNe(adToBs(a.admission_date)) }}</b> गतेका दिन यस उपचार केन्द्रमा पूर्णकालिन आवासीय रुपमा भर्ना गरिएको थियो ।</p>
        <p class="indent">यहाँको बसाई अवधिमा हामीले उहाँलाई सलिन तथा शान्तको व्यवहारमा पाएकाले यस सुधार केन्द्रबाट मिति <b class="fill">{{ toNe(adToBs(a.discharge_date)) }}</b> मा सकारात्मक डिस्चार्ज प्रदान गरिएको छ । अब आउने दिनको हामी उहाँको निरन्तर सुधार र पुर्नस्थापनाको कामना गर्दछौं ।</p>
      </div>
      <div v-else class="cert-body">
        <p>This is to certify that {{ { male: 'Mr.', female: 'Ms.' }[p.gender] || 'Mr./Ms.' }} <b class="fill">{{ p.full_name }}</b>, {{ patientIs.en }} Mr./Ms. <b class="fill">{{ guardianName }}</b>,
          was admitted to this treatment centre as a full-time residential patient on <b class="fill">{{ adToBs(a.admission_date) }} BS ({{ date(a.admission_date) }})</b>.</p>
        <p class="indent">During the stay we found the patient polite and calm in behaviour, and a positive discharge has therefore been granted from this rehabilitation centre on <b class="fill">{{ adToBs(a.discharge_date) }} BS ({{ date(a.discharge_date) }})</b>. We wish them continued improvement and rehabilitation in the days ahead.</p>
      </div>

      <div v-if="a.discharge_advice || a.follow_up_date" class="text-sm mt-4 space-y-1">
        <p v-if="a.discharge_advice"><b>{{ ne ? 'सल्लाह' : 'Advice' }}:</b> {{ a.discharge_advice }}</p>
        <p v-if="a.follow_up_date"><b>{{ ne ? 'फलोअप मिति' : 'Follow-up' }}:</b> {{ ne ? toNe(adToBs(a.follow_up_date)) : dual(a.follow_up_date) }}</p>
      </div>

      <footer class="grid grid-cols-2 gap-x-16 gap-y-12 mt-16 text-sm">
        <div><div>{{ ne ? 'उपचारार्थको दस्तखत' : "Patient's signature" }}: ........................</div><div class="mt-3">{{ ne ? 'नाम' : 'Name' }}: <b>{{ p.full_name }}</b></div></div>
        <div><div>{{ ne ? 'परामर्श दाताको दस्तखत' : "Counsellor's signature" }}: ........................</div><div class="mt-3">{{ ne ? 'नाम' : 'Name' }}: <b>{{ a.assigned_staff?.name || '........................' }}</b></div></div>
        <div><div>{{ ne ? 'अभिभावकको दस्तखत' : "Guardian's signature" }}: ........................</div><div class="mt-3">{{ ne ? 'नाम' : 'Name' }}: <b>{{ guardianName }}</b></div></div>
      </footer>
    </article>
  </div>
</template>

<script setup>
// Printable A4 discharge summary for one finished treatment. "Download PDF" uses the browser's own Save-as-PDF,
// so nothing is generated or stored on the server.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import Button from 'primevue/button'
import Skeleton from 'primevue/skeleton'
import SelectButton from 'primevue/selectbutton'
import EmptyState from '@/components/EmptyState.vue'
import BackLink from '@/components/BackLink.vue'
import http from '@/api/http'
import { useAuth } from '@/stores/auth'
import { adToBs, date, dual } from '@/utils/format'


const auth = useAuth(); const route = useRoute()
const p = ref(null); const loadError = ref(''); const hint = ref(false)
const brand = computed(() => auth.rehab?.branding || {})
const brandName = computed(() => brand.value.name || auth.rehab?.name || 'Rehabilitation Centre')
const logo = computed(() => brand.value.logo_url || auth.rehab?.logo_url)
const a = computed(() => (p.value?.admissions || []).find((x) => String(x.id) === String(route.params.admissionId)) || null)
// Form language is chosen on this page (Nepali by default), independent of the app's EN/ने switch.
const lang = ref(route.query.lang === 'en' ? 'en' : 'ne')
const ne = computed(() => lang.value === 'ne')
const toNe = (v) => String(v || '').replace(/[0-9]/g, (d) => '०१२३४५६७८९'[d])
const guardianName = computed(() => a.value?.handed_over_to || p.value?.responsible_name || '........................')
const guardianRel = computed(() => a.value?.handed_over_relationship || p.value?.responsible_relationship || '')
// The record says what the guardian is to the patient ("Father"); the certificate says what the patient is to the
// guardian ("son of"), so the relationship is turned around here.
const PATIENT_IS = {
  Father: { m: ['छोरा', 'son of'], f: ['छोरी', 'daughter of'], o: ['सन्तान', 'child of'] },
  Brother: { m: ['दाजु/भाइ', 'brother of'], f: ['दिदी/बहिनी', 'sister of'], o: ['दाजुभाइ/दिदीबहिनी', 'sibling of'] },
  Spouse: { m: ['श्रीमान्', 'husband of'], f: ['श्रीमती', 'wife of'], o: ['जीवनसाथी', 'spouse of'] },
  Son: { m: ['बुवा', 'father of'], f: ['आमा', 'mother of'], o: ['अभिभावक', 'parent of'] },
  Guardian: { o: ['संरक्षित', 'under the guardianship of'] },
  Relative: { o: ['आफन्त', 'relative of'] },
  Friend: { o: ['साथी', 'friend of'] },
}
Object.assign(PATIENT_IS, { Mother: PATIENT_IS.Father, Sister: PATIENT_IS.Brother, Daughter: PATIENT_IS.Son })
const patientIs = computed(() => {
  const r = guardianRel.value
  const set = PATIENT_IS[r]
  if (!set) return { ne: r ? `(${r})` : '(....................)', en: r ? `related (${r}) to` : 'related (....................) to' }
  const [neText, enText] = set[{ male: 'm', female: 'f' }[p.value?.gender]] || set.o
  return { ne: neText, en: enText }
})
const oldTitle = document.title

function print() { window.print() }
function download() {
  // The browser names the saved PDF after the page title.
  document.title = `Discharge-${p.value.patient_code}-T${a.value.treatment_number}-${lang.value}`
  hint.value = true
  setTimeout(() => { window.print(); document.title = oldTitle }, 50)
}

onMounted(async () => {
  try {
    p.value = (await http.get(`/patients/${route.params.id}`)).data
    if (!a.value) loadError.value = 'This treatment was not found for this patient.'
    else if (a.value.status !== 'discharged') loadError.value = 'This treatment has not been discharged yet.'
  } catch (e) { loadError.value = e.message }
})
onBeforeUnmount(() => { document.title = oldTitle })
</script>

<style scoped>
.print-sheet { width: 210mm; min-height: 297mm; padding: 14mm 16mm; box-sizing: border-box; }
.print-sheet section { margin-top: 16px; break-inside: avoid; }
.print-sheet h2.cert-title { background: none; border: 0; padding: 0; text-transform: none; letter-spacing: 0; text-align: center; font-size: 22px; font-weight: 700; margin-top: 14px; text-decoration: underline; text-underline-offset: 6px; }
.cert-body { margin-top: 18px; font-size: 15px; line-height: 2.1; text-align: justify; }
.cert-body .indent { text-indent: 3em; margin-top: 6px; }
.cert-body .fill { font-weight: 600; border-bottom: 1px dotted #334155; padding: 0 4px; }
.print-sheet h2 { font-size: 13px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; background: #f1f5f9; padding: 5px 8px; margin-bottom: 8px; border-left: 3px solid #0f766e; }
.sheet-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 20px; font-size: 12.5px; }
.sheet-grid > div { display: grid; grid-template-columns: 42mm 1fr; gap: 6px; border-bottom: 1px dotted #cbd5e1; padding-bottom: 3px; }
.sheet-grid > div.wide { grid-column: 1 / -1; }
.sheet-grid dt { color: #475569; }
.sheet-grid dd { font-weight: 500; }
@media screen { .print-sheet { max-width: 100%; } }
@media screen and (max-width: 860px) { .print-sheet { width: 100%; min-height: 0; padding: 18px; } .sheet-grid { grid-template-columns: 1fr; } }
</style>

<style>
@media print {
  @page { size: A4; margin: 0; }
  body { background: #fff !important; }
  aside, header.sticky, .no-print, .p-toast { display: none !important; }
  main { padding: 0 !important; max-width: none !important; }
  main > * { margin: 0 !important; }
  .lg\:pl-\[264px\] { padding-left: 0 !important; }
  .lg\:left-\[264px\].fixed { display: none !important; }
  .patient-print-page .print-sheet { box-shadow: none !important; border: 0 !important; width: 210mm !important; min-height: 296mm !important; margin: 0 !important; }
  .patient-print-page .print-sheet.cert header { display: block !important; } /* logo left, name centred */
}
</style>
