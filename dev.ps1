<#
.SYNOPSIS
  Raccourcis pour l'environnement de dev Murders (Docker).
.EXAMPLE
  ./dev.ps1 up        # démarre les conteneurs
  ./dev.ps1 init      # installe WordPress + plugin + données de test
  ./dev.ps1 wp plugin list
  ./dev.ps1 test      # lance PHPUnit
  ./dev.ps1 reset     # détruit tout (volumes compris) et réinstalle
#>
param(
    [Parameter(Position = 0)][string]$Command = 'help',
    [Parameter(Position = 1, ValueFromRemainingArguments = $true)][string[]]$Rest
)

# Pas de 'Stop' : PowerShell 5.1 transforme la sortie stderr de docker en erreur fatale.
$ErrorActionPreference = 'Continue'
Set-Location $PSScriptRoot

function Invoke-Tools([string[]]$Arguments) {
    docker compose run --rm wpcli @Arguments
}

switch ($Command) {
    'up'    { docker compose up -d --build; Write-Host "Site : http://localhost:8090  |  phpMyAdmin : http://localhost:8091  |  Mailpit : http://localhost:8025" }
    'down'  { docker compose down }
    'init'  { Invoke-Tools @('sh', '/usr/local/bin/wp-init.sh') }
    'reset' {
        docker compose down -v
        docker compose up -d --build
        Invoke-Tools @('sh', '/usr/local/bin/wp-init.sh')
    }
    'wp'       { Invoke-Tools (@('wp') + $Rest) }
    'composer' { Invoke-Tools (@('composer', '-d', 'wp-content/plugins/murder-manager') + $Rest) }
    'test'     { Invoke-Tools (@('composer', '-d', 'wp-content/plugins/murder-manager', 'test', '--') + $Rest) }
    'logs'     { docker compose logs -f @Rest }
    'debuglog' { docker compose exec wordpress tail -n 100 -f /var/www/html/wp-content/debug.log }
    'shell'    { Invoke-Tools @('sh') }
    default {
        Write-Host 'Commandes : up | down | init | reset | wp <args> | composer <args> | test [args] | logs [service] | debuglog | shell'
    }
}
