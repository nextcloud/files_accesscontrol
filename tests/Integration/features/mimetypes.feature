
  Feature: Mimetype blocking
  Background:
    Given user "test1" exists
    Given as user "test1"
    And using new dav path

   Scenario: Can properly block path detected mimetypes for application/javascript
    And user "admin" creates global flow with 200
    | name      | Admin flow                       |
    | class     | OCA\FilesAccessControl\Operation |
    | entity    | OCA\WorkflowEngine\Entity\File   |
    | events    | []                               |
    | operation | deny                             |
    | checks-0  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "is", "value": "application/javascript"} |
    Given User "test1" uploads file "data/code.js" to "/code.js"
    And The webdav response should have a status code "403"
    And Downloading file "/code.js" as "test1"
    And The webdav response should have a status code "404"

   # https://github.com/nextcloud/server/pull/23096
   Scenario: Can properly block path detected mimetypes for text/plain
    And user "admin" creates global flow with 200
    | name      | Admin flow                       |
    | class     | OCA\FilesAccessControl\Operation |
    | entity    | OCA\WorkflowEngine\Entity\File   |
    | events    | []                               |
    | operation | deny                             |
    | checks-0  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "is", "value": "text/plain"} |
    Given User "test1" uploads file "data/code.js" to "/code.js"
    And The webdav response should have a status code "201"
    And Downloading file "/code.js" as "test1"
    And The webdav response should have a status code "200"
    Given User "test1" uploads file "data/code.js" to "/code.txt"
    And The webdav response should have a status code "403"
    And Downloading file "/code.txt" as "test1"
    And The webdav response should have a status code "404"

  Scenario: Can properly block path detected mimetypes for application/octet-stream
    And user "admin" creates global flow with 200
    | name      | Admin flow                       |
    | class     | OCA\FilesAccessControl\Operation |
    | entity    | OCA\WorkflowEngine\Entity\File   |
    | events    | []                               |
    | operation | deny                             |
    | checks-0  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "is", "value": "application/octet-stream"} |
    Given User "test1" uploads file "data/hello" to "/hello"
    And The webdav response should have a status code "403"
    And Downloading file "/hello" as "test1"
    And The webdav response should have a status code "404"
    Given User "test1" uploads file "data/nc.exe" to "/nc"
    And The webdav response should have a status code "403"
    And Downloading file "/nc" as "test1"
    And The webdav response should have a status code "404"

  Scenario: Can properly block path detected mimetypes for application/x-ms-dos-executable by extension
    And user "admin" creates global flow with 200
    | name      | Admin flow                       |
    | class     | OCA\FilesAccessControl\Operation |
    | entity    | OCA\WorkflowEngine\Entity\File   |
    | events    | []                               |
    | operation | deny                             |
    | checks-0  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "is", "value": "application/x-ms-dos-executable"} |
    Given User "test1" uploads file "data/nc.exe" to "/nc.exe"
    And The webdav response should have a status code "403"
    And Downloading file "/nc.exe" as "test1"
    And The webdav response should have a status code "404"

  Scenario: Blocking anything but folders still allows to rename folders
    Given User "test1" uploads file "data/hello" to "/hello"
    And user "admin" creates global flow with 200
    | name      | Admin flow                       |
    | class     | OCA\FilesAccessControl\Operation |
    | entity    | OCA\WorkflowEngine\Entity\File   |
    | events    | []                               |
    | operation | deny                             |
    | checks-0  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "!is", "value": "httpd/unix-directory"} |
    Given User "test1" created a folder "/folder"
    And The webdav response should have a status code "201"
    When User "test1" moves folder "/folder" to "/folder-renamed"
    And The webdav response should have a status code "201"
    When User "test1" copies folder "/folder-renamed" to "/folder-copied"
    And The webdav response should have a status code "201"
    When User "test1" moves file "/hello" to "/hello.txt"
    And The webdav response should have a status code "403"
    When User "test1" copies file "/hello" to "/hello.txt"
    And The webdav response should have a status code "403"

  Scenario: Blocking by mimetype works in trashbin
    Given User "test1" uploads file "data/textfile.txt" to "/foobar.txt"
    And user "admin" creates global flow with 200
    | name      | Admin flow                       |
    | class     | OCA\FilesAccessControl\Operation |
    | entity    | OCA\WorkflowEngine\Entity\File   |
    | events    | []                               |
    | operation | deny                             |
    | checks-0  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "!is", "value": "httpd/unix-directory"} |
    | checks-1  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "!is", "value": "text/plain"} |
    When User "test1" deletes file "/foobar.txt"
    Then The webdav response should have a status code "204"

  Scenario: Blocking by mimetype works in trashbin of groupfolders
    Given group "group886" exists
    And user "test1" is member of group "group886"
    And setup group folder "Folder886" for group "group886"
    Given User "test1" uploads file "data/textfile.txt" to "/Folder886/foobar.txt"
    Then The webdav response should have a status code "201"
    And user "admin" creates global flow with 200
    | name      | Admin flow                       |
    | class     | OCA\FilesAccessControl\Operation |
    | entity    | OCA\WorkflowEngine\Entity\File   |
    | events    | []                               |
    | operation | deny                             |
    | checks-0  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "!is", "value": "httpd/unix-directory"} |
    | checks-1  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "!is", "value": "text/plain"} |
    When User "test1" deletes file "/Folder886/foobar.txt"
    Then The webdav response should have a status code "204"

  Scenario: Blocking by mimetype does not block versions of groupfolders
    Given group "groupversions" exists
    And user "test1" is member of group "groupversions"
    And setup group folder "FolderVersions" for group "groupversions"
    Given User "test1" uploads file "data/textfile.txt" to "/FolderVersions/foobar.txt" with mtime "1700000000"
    Then The webdav response should have a status code "201"
    And user "admin" creates global flow with 200
    | name      | Admin flow                       |
    | class     | OCA\FilesAccessControl\Operation |
    | entity    | OCA\WorkflowEngine\Entity\File   |
    | events    | []                               |
    | operation | deny                             |
    | checks-0  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "!is", "value": "httpd/unix-directory"} |
    | checks-1  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "!is", "value": "text/plain"} |
    When User "test1" uploads file "data/textfile-2.txt" to "/FolderVersions/foobar.txt"
    Then The webdav response should have a status code "204"
    And User "test1" sees 2 versions of file "/FolderVersions/foobar.txt"

  Scenario: Blocking by tag does not block versions of groupfolders
    Given Ensure tag exists
    And group "groupversions" exists
    And user "test1" is member of group "groupversions"
    And setup group folder "FolderVersions" for group "groupversions"
    Given User "test1" uploads file "data/textfile.txt" to "/FolderVersions/foobar.txt" with mtime "1700000000"
    Then The webdav response should have a status code "201"
    And user "test1" tags file "/FolderVersions/foobar.txt"
    And user "admin" creates global flow with 200
    | name      | Admin flow                       |
    | class     | OCA\FilesAccessControl\Operation |
    | entity    | OCA\WorkflowEngine\Entity\File   |
    | events    | []                               |
    | operation | deny                             |
    | checks-0  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "!is", "value": "httpd/unix-directory"} |
    | checks-1  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileSystemTags", "operator": "!is", "value": "{{{FILES_ACCESSCONTROL_INTEGRATIONTEST_TAGID}}}"} |
    When User "test1" uploads file "data/textfile-2.txt" to "/FolderVersions/foobar.txt"
    Then The webdav response should have a status code "204"
    And User "test1" sees 2 versions of file "/FolderVersions/foobar.txt"

  Scenario: Blocking by tag does not block versions of files moved out of groupfolders
    Given Ensure tag exists
    And group "groupversions" exists
    And user "test1" is member of group "groupversions"
    And setup group folder "FolderVersions" for group "groupversions"
    Given User "test1" uploads file "data/textfile.txt" to "/FolderVersions/foobar.txt" with mtime "1700000000"
    Then The webdav response should have a status code "201"
    When User "test1" uploads file "data/textfile-2.txt" to "/FolderVersions/foobar.txt"
    Then The webdav response should have a status code "204"
    And user "test1" tags file "/FolderVersions/foobar.txt"
    And User "test1" created a folder "/Approved"
    And user "test1" tags file "/Approved"
    And user "admin" creates global flow with 200
    | name      | Admin flow                       |
    | class     | OCA\FilesAccessControl\Operation |
    | entity    | OCA\WorkflowEngine\Entity\File   |
    | events    | []                               |
    | operation | deny                             |
    | checks-0  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileMimeType", "operator": "!is", "value": "httpd/unix-directory"} |
    | checks-1  | {"class":"OCA\\\\WorkflowEngine\\\\Check\\\\FileSystemTags", "operator": "!is", "value": "{{{FILES_ACCESSCONTROL_INTEGRATIONTEST_TAGID}}}"} |
    When User "test1" moves file "/FolderVersions/foobar.txt" to "/Approved/foobar.txt"
    Then The webdav response should have a status code "201"
    And User "test1" sees 2 versions of file "/Approved/foobar.txt"
