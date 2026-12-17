$ErrorActionPreference = 'Stop'

$baseUrl = if ($env:API_BASE_URL) { $env:API_BASE_URL.TrimEnd('/') } else { 'http://127.0.0.1:8000/api' }
$mysqlCli = if ($env:MYSQL_CLI) { $env:MYSQL_CLI } else { 'C:\xampp\mysql\bin\mysql.exe' }
$suffix = [guid]::NewGuid().ToString('N').Substring(0, 10)
$employerEmail = "employer_$suffix@example.test"
$otherEmail = "other_$suffix@example.test"
$seekerEmail = "seeker_$suffix@example.test"

function Invoke-Api {
    param(
        [string]$Method,
        [string]$Path,
        [string]$Token = '',
        $Body = $null,
        [int]$ExpectedStatus = 200
    )

    $headers = @{}
    if ($Token) {
        $headers.Authorization = "Bearer $Token"
    }

    $request = @{
        Uri = "$baseUrl$Path"
        Method = $Method
        Headers = $headers
        UseBasicParsing = $true
    }
    if ($null -ne $Body) {
        $request.ContentType = 'application/json'
        $request.Body = $Body | ConvertTo-Json -Depth 8 -Compress
    }

    try {
        $response = Invoke-WebRequest @request
        $status = [int]$response.StatusCode
        $content = $response.Content
    } catch {
        $status = [int]$_.Exception.Response.StatusCode
        $reader = New-Object System.IO.StreamReader($_.Exception.Response.GetResponseStream())
        $content = $reader.ReadToEnd()
    }

    if ($status -ne $ExpectedStatus) {
        throw "$Method $Path returned $status; expected $ExpectedStatus. $content"
    }
    if ($content) {
        return $content | ConvertFrom-Json
    }
    return $null
}

try {
    $health = Invoke-Api -Method GET -Path '/health'
    if ($health.data.status -ne 'ok') {
        throw 'Health response was not ok.'
    }

    Invoke-Api -Method POST -Path '/auth/register' -Body @{
        name = 'Test Employer'
        email = $employerEmail
        password = 'StrongPass123!'
        role = 'employer'
    } -ExpectedStatus 201 | Out-Null
    Invoke-Api -Method POST -Path '/auth/register' -Body @{
        name = 'Test Seeker'
        email = $seekerEmail
        password = 'StrongPass123!'
        role = 'job_seeker'
    } -ExpectedStatus 201 | Out-Null
    Invoke-Api -Method POST -Path '/auth/register' -Body @{
        name = 'Duplicate'
        email = $seekerEmail
        password = 'StrongPass123!'
    } -ExpectedStatus 409 | Out-Null

    $employer = Invoke-Api -Method POST -Path '/auth/login' -Body @{
        email = $employerEmail
        password = 'StrongPass123!'
    }
    $seeker = Invoke-Api -Method POST -Path '/auth/login' -Body @{
        email = $seekerEmail
        password = 'StrongPass123!'
    }
    Invoke-Api -Method POST -Path '/auth/register' -Body @{
        name = 'Other Employer'
        email = $otherEmail
        password = 'StrongPass123!'
        role = 'employer'
    } -ExpectedStatus 201 | Out-Null
    $other = Invoke-Api -Method POST -Path '/auth/login' -Body @{
        email = $otherEmail
        password = 'StrongPass123!'
    }

    $job = Invoke-Api -Method POST -Path '/jobs' -Token $employer.data.token -Body @{
        title = 'Weekend market assistant'
        description = 'Help local market vendors set up and serve customers.'
        location = 'Kigali'
        employment_type = 'Part-time'
        pay = 15000
    } -ExpectedStatus 201
    Invoke-Api -Method POST -Path '/jobs' -Body @{
        title = 'Unauthorized job'
        description = 'This request must fail without an authenticated user.'
        location = 'Kigali'
        employment_type = 'Full-time'
    } -ExpectedStatus 401 | Out-Null
    Invoke-Api -Method PATCH -Path "/jobs/$($job.data.job.id)" -Token $other.data.token -Body @{
        status = 'closed'
    } -ExpectedStatus 403 | Out-Null

    $application = Invoke-Api -Method POST -Path "/jobs/$($job.data.job.id)/applications" -Token $seeker.data.token -Body @{
        cover_letter = 'I would like to apply for this opportunity.'
    } -ExpectedStatus 201
    Invoke-Api -Method POST -Path "/jobs/$($job.data.job.id)/applications" -Token $seeker.data.token -Body @{
        cover_letter = 'Duplicate application.'
    } -ExpectedStatus 409 | Out-Null
    $updated = Invoke-Api -Method PATCH -Path "/applications/$($application.data.application.id)" -Token $employer.data.token -Body @{
        status = 'reviewed'
    }
    if ($updated.data.application.status -ne 'reviewed') {
        throw 'Application status was not updated.'
    }

    $jobs = Invoke-Api -Method GET -Path '/jobs?q=market'
    if ($jobs.data.jobs.Count -lt 1) {
        throw 'Job search did not return the created job.'
    }
    Invoke-Api -Method GET -Path '/jobs?q[]=invalid' -ExpectedStatus 422 | Out-Null
    Invoke-Api -Method POST -Path '/auth/logout' -Token $seeker.data.token | Out-Null
    Invoke-Api -Method GET -Path '/applications' -Token $seeker.data.token -ExpectedStatus 401 | Out-Null

    Write-Output 'PASS: health, registration, login, duplicate protection, job CRUD access, search, applications, authorization, status update, and logout.'
} finally {
    if (Test-Path $mysqlCli) {
        $sql = "DELETE FROM users WHERE email IN ('$employerEmail', '$otherEmail', '$seekerEmail');"
        & $mysqlCli -u root informal_jobs -e $sql
        if ($LASTEXITCODE -ne 0) {
            Write-Warning 'Smoke-test accounts could not be removed from the database.'
        }
    } else {
        Write-Warning "MySQL client not found at $mysqlCli; remove the three generated smoke-test accounts manually."
    }
}
