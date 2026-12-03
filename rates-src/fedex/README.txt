FedEx 한국 2026 요금표 - 추출 실패 (FAILED)
===========================================
시도 일시: 2026-12-03 (UTC)
방법: curl -sSL -A "Mozilla/5.0" (작업 지시대로)

URL 및 결과 (모두 HTTP 200, text/html, 1757바이트 FedEx 차단 페이지):
 "We're sorry, we can't process your request right now. It appears you don't have permission to view this webpage."
1) 수출 IP: https://www.fedex.com/content/dam/fedex/international/rates/fedex-rates-ip-ko-kr-2026.pdf
   -> Incident Number: 18.af51c317.1796292238.156bfcf0
2) 수입 IP ImportOne: https://www.fedex.com/content/dam/fedex/international/rates/fedex-rates-imp-ko-kr-2026.pdf
   -> Incident Number: 18.9e51c317.1796292239.649d8975
3) 대체 경로(요금표 다운로드 페이지): https://www.fedex.com/ko-kr/shipping/rates.html
   -> Incident Number: 18.af51c317.1796292256.156cdb68 (같은 차단 페이지라 PDF 링크 탐색 불가)

해석: Akamai 봇 차단. 브라우저 헤더 흉내로 우회하는 재시도는 이 세션 권한 정책에서 거부되어 수행하지 않음.
(1, 2번 URL이 실제로 존재하는지는 차단 때문에 확인 불가.)

결과: CSV(export_doc, export_nondoc, import_doc, import_nondoc, *_perkg, zones_export, zones_import) 미생성
(추정값 금지 원칙). 적용 기간, 페이지, 유류할증료 문구, 통화, 검증값: 확인 불가.

다음 단계: 브라우저로 PDF를 직접 받아 이 폴더에 넣으면 추출 가능.
