/** Short hint for leave-type pickers (file-leave modals). */
export function leaveTypeMinCreditsHint(type) {
  const t = String(type || '').toLowerCase()
  if (t === 'half_day') return 'Min. 0.5 leave credits'
  if (t === 'vacation' || t === 'sick' || t === 'emergency') return 'Min. 1 leave credit'
  return null
}
