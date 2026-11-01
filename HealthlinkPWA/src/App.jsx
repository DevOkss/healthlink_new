import { Providers } from './app/providers'
import { Router } from './app/router'
import { InstallPrompt } from './components/status/InstallPrompt'
import './index.css'

export default function App() {
  return <Providers><Router /><InstallPrompt /></Providers>
}
