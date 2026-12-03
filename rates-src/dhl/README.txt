DHL Express 한국(South Korea) 2026 Service & Rate Guide — 요금표 추출 데이터
=====================================================================

원본 PDF
--------
- 사용한 파일: service_and_rate_guide_kr_en_2026.pdf (영문판, 이 폴더에 원본 그대로 저장)
- URL: https://mydhl.express.dhl/content/dam/downloads/kr/en/rate-guide/service_and_rate_guide_kr_en_2026.pdf.coredownload.pdf
- 받은 날짜: 2026-12-03 (UTC)
- 크기 6,127,632 bytes, 29쪽. PDF 메타데이터: Title "DHL Express Service & Rate Guide 2026: South Korea",
  CreationDate 2025-11-26, ModDate 2026-06-18.
- 한국어판은 받지 못함 (아래 "다운로드 오류" 참고). 그래서 국가명은 영문 그대로다(PDF에 한글명 없음).

다운로드 오류 (한국어판)
-----------------------
curl -L -A "Mozilla/5.0" 로 시도, 2026-12-03:
- https://www.dhl.com/discover/content/dam/korea/service/service_and_rate_guide_kr_ko_2026.pdf
    HTTP/2: "curl: (92) HTTP/2 stream 1 was not closed cleanly: INTERNAL_ERROR (err 2)"
    --http1.1: "curl: (52) Empty reply from server"
- https://www.dhl.com/discover/content/dam/korea/service/Worldwid/%28%ED%95%9C%EA%B8%80%29South%20Korea%20Korean%20SARG26%20Full%20v5.pdf
    --http1.1: "curl: (52) Empty reply from server"
- 영문 URL(mydhl.express.dhl)은 HTTP 200, application/pdf 로 정상 수신.

적용 기간 / 기준 (PDF 29쪽 원문)
-------------------------------
"Valid: 1st January 2026"
"The information in this guide is correct as of 1st January 2026.
 DHL reserves the right to amend or modify any of the information at any time."
요금표 하단 원문 (26쪽, 28쪽):
"Rates are in KRW and exclude customs duties, taxes, clearance-related charges, VAT and all surcharges."
"The billing weight is rounded up to the nearest 0.5kg for shipments up to 30kg, and to the nearest 1kg
 thereafter. Each piece weight is rounded up to the nearest 0.5kg."

유류할증료 (fuel surcharge): 별도 (요금표에 포함되지 않음)
- 26/28쪽: "...exclude customs duties, taxes, clearance-related charges, VAT and all surcharges."
- 21쪽 Surcharges 표: "Fuel Surcharge | Per shipment | Percentage of transportation and additional charges, as per index"
- 11쪽: "The jet fuel surcharge will be based on the daily average spot prices for U.S. Gulf Coast (USGC)
  kerosene-type jet fuel ..." / "The fuel surcharge applies to the transportation charges and to the services
  and surcharges (where applicable)..."

파일 · 출처 페이지 · 크기 (행 수는 헤더 제외, 열 수는 헤더 포함)
------------------------------------------------------------
파일                          PDF 페이지  행  열  내용
export_doc.csv                25          4   9   수출 DHL EXPRESS WORLDWIDE "Documents only up to 2kg" (0.5~2kg)
export_nondoc.csv             25-26       60  9   수출 "Documents from 2.5kg and non-documents from 0.5kg" (0.5~30kg, 0.5kg 단위)
export_nondoc_perkg.csv       26          3   9   수출 "Multiplier rate per 1kg" (30.1-70.0 / 70.1-300.0 / 300.1-3,000*)
import_doc.csv                27          4   9   수입 DHL EXPRESS WORLDWIDE IMPORT "Documents only up to 2kg"
import_nondoc.csv             27-28       60  9   수입 "Documents from 2.5kg and non-documents from 0.5kg" (0.5~30kg)
import_nondoc_perkg.csv       28          3   9   수입 "Multiplier rate per 1kg"
zones_export.csv              23-24       233 2   SERVICE CAPABILITY AND RATING ZONES (국가명,지역)
zones_import.csv              23-24       233 2   위와 동일한 표 (아래 주의 참고)

열: 중량(kg),1지역..8지역 (PDF의 Zone 1..Zone 8). 숫자는 PDF 값에서 천 단위 쉼표만 제거.
*_perkg.csv 첫 열은 PDF의 중량구간 문자열 그대로 ("300.1 - 3,000*" 의 * 는 PDF 각주: 3,000kg 초과 불가 등).

주의 (PDF 구조 그대로 기록, 해석 아님)
-------------------------------------
- 서류(Documents) 전용 표는 PDF에 2kg까지만 있다. PDF 표 제목대로 2.5kg 이상 서류는
  "Documents from 2.5kg and non-documents from 0.5kg" 표(= *_nondoc.csv)를 쓴다. *_doc.csv 에 2.5kg 이상 행을 만들어 넣지 않았다.
- 30kg 초과 kg당 요금(Multiplier rate per 1kg)은 그 표 바로 아래에만 있으며 서류/비서류 공통 표의 일부다. *_nondoc_perkg.csv 로 저장.
- PDF(영문판)의 지역 구분표는 하나뿐이며 열은 "Zone" 하나다(수출/수입 구분 없음). 수입 요금표도 같은 Zone 1~8을 쓴다.
  그래서 zones_export.csv 와 zones_import.csv 는 같은 내용이다.
- "Korea, Rep. of (South)" 의 지역 값은 PDF에 "–" 로 표기 → 그대로 "–" 로 저장.
- 지역표 행 순서는 PDF 순서(23쪽 왼쪽 열, 23쪽 오른쪽 열, 24쪽 왼쪽 열, 24쪽 오른쪽 열).
- 지역표의 서비스 가능 여부(12:00/10:30/9:00) 표시는 그림 기호라 텍스트로 추출되지 않아 제외.
- DHL Express 12:00 / 10:30 / 9:00 은 별도 표 없이 Worldwide 요금에 가산:
  수출(26쪽) +20,000 / +30,000 / +55,000 KRW. 수입(28쪽)은 "DHL Express 12:00 ... Add KRW 20,000" 문구만 있음.

검증용 값 (PDF에서 직접 확인)
---------------------------
- 수출 비서류 0.5kg 1지역: 140,700 (25쪽)
- 수출 비서류 0.5kg 5지역: 155,300 (25쪽)
- 수출 서류 0.5kg 1지역: 59,000 (25쪽)
- 수입 비서류 0.5kg 1지역: 161,800 (27쪽)

추출 방법 · 검증
---------------
- pdftotext -layout 로 23~28쪽 텍스트 추출 후 정규식 파싱 (pdfplumber 설치는 이 환경에서 허용되지 않아 사용 안 함).
- 교차검증: 64행×2(수출·수입) 모든 행을 pdftotext -raw 출력과 문자열 대조 → 불일치 0.
- 페이지별 숫자 행 개수 대조: 25쪽 40행, 26쪽 27행, 27쪽 40행, 28쪽 27행 모두 CSV에 반영.
- 단조 증가 검사(같은 지역에서 중량이 커질 때 값이 줄지 않음): 6개 요금 CSV 모두 위반 0건.
- 지역표: 23~24쪽 표 영역의 모든 줄이 (국가명, 지역)으로 빠짐없이 파싱됨(미파싱 줄 0).
