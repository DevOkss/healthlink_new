import { differenceInYears, differenceInMonths } from 'date-fns'

export const ageYears = (birthDate, at = new Date()) => differenceInYears(at, new Date(birthDate))
export const ageMonths = (birthDate, at = new Date()) => differenceInMonths(at, new Date(birthDate))
export const eligibleDeworming = (birthDate) => { const y = ageYears(birthDate); return y >= 1 && y <= 19 }
export const eligibleVitaminA = (birthDate) => { const m = ageMonths(birthDate); return m >= 6 && m <= 59 }
export const eligibleFamilyPlanning = (birthDate, sex) => ageYears(birthDate) >= 15 && String(sex).toLowerCase().startsWith('f')
