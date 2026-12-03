UPS 2026 Rate and Service Guide Korea - 추출 실패 (FAILED)
=========================================================
시도 일시: 2026-12-03 (UTC)
방법: curl -sSL -A "Mozilla/5.0" (작업 지시대로)

URL 및 결과:
1) 한국어: https://assets.ups.com/adobe/assets/urn:aaid:aem:a1ff8cf3-7b65-495d-ba2b-e19075e00187/original/as/preview-service-guide-kr-ko.pdf
   -> HTTP 200, Content-Type: application/blank, 본문 30바이트(PDF 아님):
      0.af51c317.1796292237.156becd3
2) 영문: https://assets.ups.com/adobe/assets/urn:aaid:aem:7c380376-fdb1-4329-9fc5-c4b0bb63cb40/original/as/service-guide-kr-gb-en.pdf
   -> HTTP 200, Content-Type: application/blank, 본문 30바이트(PDF 아님, Akamai 형식 incident ID 문자열)

해석: CDN 봇 차단(Akamai)이 PDF 대신 incident ID만 반환함. 브라우저 헤더를 흉내 내 차단을 우회하는
재시도는 이 세션의 권한 정책에서 거부되어 수행하지 않음.

결과: PDF 원본을 받지 못해 export_doc.csv / export_nondoc.csv / import_doc.csv / import_nondoc.csv /
*_perkg.csv / zones_export.csv / zones_import.csv 를 만들지 않음 (추정값 금지 원칙).
적용 기간(2026년 6월 7일부터), 표 페이지, 유류할증료 문구, 통화, 검증값: PDF 미확보로 확인 불가.

다음 단계: 브라우저로 위 URL에서 PDF를 직접 받아 이 폴더에 넣으면 추출 가능.
