import { getOptionVariable, getServerVariable } from './serverVariables'

export { getOptionVariable, getServerVariable }

function getThemes() {
  const themes = getOptionVariable('themes', {})

  const formattedTheme: Array<{
    key: string
    title: string
  }> = []

  Object.keys(themes).map(key => {
    const title = (key.charAt(0).toUpperCase() + key.slice(1)).split('-').join(' ')
    formattedTheme.push({
      title,
      key
    })
  })
  formattedTheme.push({ key: 'default', title: 'Default' })
  return formattedTheme
}

const config = {
  IS_DEV: true,
  PRODUCT_NAME: 'Bit File Manager',
  PLUGIN_SLUG: getServerVariable('pluginSlug'),
  AJAX_URL: getServerVariable('ajaxURL', '://wp-admin/admin-ajax.php'),
  API_BASE: getServerVariable('apiBase', '://wp-admin/admin-ajax.php'),
  ROOT_URL: getServerVariable('rootURL', '://'),
  BASE_URL: getServerVariable('baseURL', ''),
  LOGIN_URL: getServerVariable('loginURL', ''),
  NONCE: getServerVariable('nonce', ''),
  ACTION: getServerVariable('action', ''),
  TELEMETRY: getServerVariable('telemetry', {}),
  ROUTE_PREFIX: getServerVariable('routePrefix', 'bitapps_fm_'),
  BANNER: null, // getOptionVariable('banner', null),
  SYS_INFO: getServerVariable('sys_info', null),
  THEMES: getThemes(),
  THEME: getOptionVariable('theme', 'default'),
  LANG: getOptionVariable('lang', 'en'),
  ViewType: getOptionVariable('defaultView', 'icons')
}

export default config
