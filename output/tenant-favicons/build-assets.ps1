$ErrorActionPreference = 'Stop'
$assetRoot = $PSScriptRoot
$brands = @(
    @{ Key = 'flex'; Name = 'Flex Fitness Gym'; ShortName = 'Flex Fitness'; GymId = 1 },
    @{ Key = 'premium'; Name = 'Premium Fitness'; ShortName = 'Premium Fitness'; GymId = 2 }
)
foreach ($brand in $brands) {
    $destination = Join-Path $assetRoot $brand.Key
    New-Item -ItemType Directory -Path $destination -Force | Out-Null
    foreach ($size in @(16, 32, 180, 192, 512)) {
        $inner = [Math]::Max(14, [Math]::Round($size * 0.94))
        & magick (Join-Path $assetRoot ($brand.Key + '-logo.png')) -trim +repage -resize ($inner.ToString() + 'x' + $inner) -background black -gravity center -extent ($size.ToString() + 'x' + $size) -alpha remove -alpha off (Join-Path $destination ('favicon-' + $size + 'x' + $size + '.png'))
        if ($LASTEXITCODE -ne 0) { throw 'Icon conversion failed' }
    }
    $manifest = [ordered]@{
        name = $brand.Name
        short_name = $brand.ShortName
        id = '/'
        start_url = '/'
        scope = '/'
        display = 'standalone'
        background_color = '#000000'
        theme_color = '#000000'
        icons = @(192, 512 | ForEach-Object {
            [ordered]@{
                src = ('/storage/website/' + $brand.GymId + '/branding/20260925/favicon-' + $_ + 'x' + $_ + '.png')
                sizes = ($_.ToString() + 'x' + $_)
                type = 'image/png'
                purpose = 'any'
            }
        })
    }
    [IO.File]::WriteAllText((Join-Path $destination 'site.webmanifest'), ($manifest | ConvertTo-Json -Depth 5) + "`n", [Text.UTF8Encoding]::new($false))
}
