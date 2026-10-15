import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import '@fontsource/dm-sans/400.css'
import '@fontsource/dm-sans/500.css'
import '@fontsource/dm-sans/700.css'
import App from './App.jsx'
import { Splash } from './components/status/Splash.jsx'

createRoot(document.getElementById('root')).render(
  <StrictMode>
    <Splash />
    <App />
  </StrictMode>,
)
