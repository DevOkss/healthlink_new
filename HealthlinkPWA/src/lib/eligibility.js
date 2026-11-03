import { differenceInYears, differenceInMonths } from 'date-fns'

export const ageYears = (birthDate, at = new Date()) => differenceInYears(at, new Date(birthDate))
export const ageMonths = (birthDate, at = new Date()) => differenceInMonths(at, new Date(birthDate))
// Family planning follows the WRA window (10–49), so a 10-year-old girl can
// take the survey while women outside the reproductive-age cohort cannot.
export const FP_MIN_AGE = 10
export const FP_MAX_AGE = 49
export const eligibleFamilyPlanning = (birthDate, sex) => {
  const age = ageYears(birthDate)
  return age >= FP_MIN_AGE && age <= FP_MAX_AGE && String(sex).toLowerCase().startsWith('f')
}
