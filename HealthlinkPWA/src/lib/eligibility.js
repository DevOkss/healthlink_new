import { differenceInYears, differenceInMonths } from 'date-fns'

export const ageYears = (birthDate, at = new Date()) => differenceInYears(at, new Date(birthDate))
export const ageMonths = (birthDate, at = new Date()) => differenceInMonths(at, new Date(birthDate))
export const eligibleFamilyPlanning = (birthDate, sex) => ageYears(birthDate) >= 15 && String(sex).toLowerCase().startsWith('f')
