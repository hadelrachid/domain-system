<#
.SYNOPSIS
    Limpa releases ANTIGAS (abaixo das N mais recentes) e tags órfãs (sem release ativa) em todos os repositórios do ecossistema DomainSystem.

.DESCRIPTION
    Garantias de segurança:
      1. Ordena explicitamente por createdAt DECRESCENTE (mais novas primeiro).
      2. NUNCA apaga a release marcada como isLatest ($true) nem sua tag.
      3. Mantém estritamente as $Keep (padrão 3) releases mais recentes e suas tags.
      4. Só remove tags órfãs se houver pelo menos 1 release mantida (nunca apaga tags de repos sem releases).
      5. Aceita -DryRun para simular sem apagar nada.
#>
param(
    [int]$Keep = 3,
    [switch]$DryRun
)

$ErrorActionPreference = 'Stop'

if ($Keep -lt 1) {
    throw "O parâmetro -Keep deve ser >= 1."
}

$gh = Get-Command gh -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Source
if (-not $gh) {
    $gh = "C:\Program Files\GitHub CLI\gh.exe"
}
if (-not (Test-Path $gh)) {
    throw "GitHub CLI (gh) não encontrado. Instale com: winget install --id GitHub.cli"
}

& $gh auth status | Out-Null
if ($LASTEXITCODE -ne 0) {
    throw "GitHub CLI não autenticado. Execute: gh auth login"
}

$repos = @(
    'hadelrachid/domain-system',
    'hadelrachid/domain-system-plugins',
    'hadelrachid/domain-system-themes',
    'hadelrachid/domain_drop',
    'hadelrachid/commerce',
    'hadelrachid/seo',
    'hadelrachid/flextheme',
    'hadelrachid/domain_blog',
    'hadelrachid/domain_mcp',
    'hadelrachid/domain_media',
    'hadelrachid/multilang',
    'hadelrachid/analytics',
    'hadelrachid/dropship_sandbox',
    'hadelrachid/rachidd_store',
    'hadelrachid/dropstore_theme'
)

Write-Host "=== Limpeza de Releases Antigas & Tags Órfãs (Keep=$Keep, DryRun=$DryRun) ==="

foreach ($repo in $repos) {
    $raw = & $gh release list --repo $repo --limit 200 --json tagName,createdAt,isLatest 2>$null
    if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($raw)) {
        Write-Host "SKIP: $repo (sem acesso ou sem releases)"
        continue
    }

    $releases = @($raw | ConvertFrom-Json)
    if ($releases.Count -eq 0) {
        Write-Host "SKIP: $repo (0 releases)"
        continue
    }

    # Ordenação explícita: mais recentes primeiro por createdAt DESC
    $sorted = @($releases | Sort-Object { [DateTime]$_.createdAt } -Descending)
    $keepList = @($sorted | Select-Object -First $Keep)
    $keepTagSet = @{}
    foreach ($k in $keepList) { $keepTagSet[$k.tagName] = $true }
    # Proteção extra: sempre preserva isLatest mesmo que esteja fora do top N
    foreach ($r in $sorted) {
        if ($r.isLatest) { $keepTagSet[$r.tagName] = $true }
    }

    # 1. Remove releases estritamente abaixo das $Keep mais recentes
    $toDelete = @($sorted | Select-Object -Skip $Keep | Where-Object {
        (-not $_.isLatest) -and (-not $keepTagSet.ContainsKey($_.tagName))
    })

    $deletedReleases = 0
    foreach ($rel in $toDelete) {
        if ($DryRun) {
            $deletedReleases++
        } else {
            & $gh release delete $rel.tagName --repo $repo --yes --cleanup-tag | Out-Null
            if ($LASTEXITCODE -eq 0) { $deletedReleases++ }
        }
    }

    # 2. Remove tags remotas órfãs (tags que não pertencem às releases mantidas)
    $orphanTagsDeleted = 0
    $tagRefsRaw = & $gh api "repos/$repo/git/matching-refs/tags" --paginate --jq '.[].ref' 2>$null
    if ($LASTEXITCODE -eq 0 -and -not [string]::IsNullOrWhiteSpace($tagRefsRaw)) {
        $tagRefs = @($tagRefsRaw -split "`r?`n" | Where-Object { $_ -like 'refs/tags/*' })
        foreach ($ref in $tagRefs) {
            $tagName = $ref.Substring('refs/tags/'.Length)
            if ($keepTagSet.ContainsKey($tagName)) {
                continue
            }
            if ($DryRun) {
                $orphanTagsDeleted++
            } else {
                $encodedTag = [Uri]::EscapeDataString($tagName)
                & $gh api -X DELETE "repos/$repo/git/refs/tags/$encodedTag" 2>$null | Out-Null
                if ($LASTEXITCODE -eq 0) { $orphanTagsDeleted++ }
            }
        }
    }

    $keptTags = ($keepTagSet.Keys | Sort-Object -Descending) -join ', '
    $modeLabel = if ($DryRun) { 'WOULD_DEL' } else { 'DELETED' }
    Write-Host "DONE: $repo KEPT=[$keptTags] ${modeLabel}_RELEASES=$deletedReleases ${modeLabel}_ORPHAN_TAGS=$orphanTagsDeleted"
}
